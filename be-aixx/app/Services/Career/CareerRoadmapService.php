<?php

namespace App\Services\Career;

use App\Models\CareerRoadmap;
use App\Models\CareerRoadmapItem;
use App\Models\Skill;
use App\Models\SkillGapAnalysis;
use App\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds a personalised roadmap from a skill-gap analysis: for each gap (most important
 * first) one step to build the skill, linked to an AIXX course or an institution course
 * when one exists. Steps are spread evenly up to the target date. AI may reorder/explain.
 */
class CareerRoadmapService
{
    public function __construct(protected CourseFinder $courses, protected CareerAi $ai)
    {
    }

    public function generate(Student $student, SkillGapAnalysis $analysis, ?string $targetDate = null, bool $useAi = true): CareerRoadmap
    {
        return DB::transaction(function () use ($student, $analysis, $targetDate, $useAi) {
            $student->careerRoadmaps()->where('status', 'active')->update(['status' => 'archived']);

            $gaps = collect($analysis->gaps ?? []);
            $end = $targetDate ? Carbon::parse($targetDate) : now()->addMonths(max(3, min(24, $gaps->count() * 2)));
            $roadmap = CareerRoadmap::create([
                'student_id' => $student->id,
                'skill_gap_analysis_id' => $analysis->id,
                'target_title' => $analysis->target_title,
                'target_date' => $end->toDateString(),
            ]);

            $steps = [];
            foreach ($gaps as $gap) {
                $skill = Skill::find($gap['skill_id']);
                if (!$skill) {
                    continue;
                }
                $inst = $this->courses->institutionCourses($skill, 1)->first();
                $aixx = $this->courses->aixxCourses($skill, 1)->first();
                $reason = "{$analysis->target_title} needs {$skill->name} at level {$gap['required_level']}; you are at level {$gap['current_level']}.";
                if ($aixx) {
                    $steps[] = ['type' => 'aixx_course', 'skill_id' => $skill->id, 'training_id' => $aixx->id, 'title' => $aixx->name, 'reason' => $reason];
                } elseif ($inst) {
                    $steps[] = ['type' => 'institution_course', 'skill_id' => $skill->id, 'institution_course_id' => $inst->id, 'title' => "{$inst->title} ({$inst->institution->name})", 'reason' => $reason];
                } else {
                    $steps[] = ['type' => 'skill', 'skill_id' => $skill->id, 'title' => "Build {$skill->name} to level {$gap['required_level']}", 'reason' => $reason];
                }
            }

            $days = max(1, now()->diffInDays($end));
            foreach ($steps as $i => $step) {
                CareerRoadmapItem::create($step + [
                    'career_roadmap_id' => $roadmap->id,
                    'sort_order' => $i + 1,
                    'target_date' => now()->addDays((int) round($days * ($i + 1) / max(1, count($steps))))->toDateString(),
                ]);
            }

            if ($useAi && $steps) {
                $data = $this->ai->json(CareerAi::KIND_ROADMAP, "Target: {$analysis->target_title} by {$end->toDateString()}.\n"
                    . 'Learner profile: ' . json_encode(ProfileSnapshot::for($student)) . "\n"
                    . 'Planned steps: ' . json_encode(collect($steps)->map(fn ($s, $i) => ['step' => $i + 1, 'title' => $s['title'], 'reason' => $s['reason']])->values()) . "\n"
                    . 'Write a 2-4 sentence motivating overview of this roadmap and a one-sentence tip for each step (same step numbers).', [
                        'type' => 'object',
                        'properties' => [
                            'summary' => ['type' => 'string'],
                            'tips' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['step' => ['type' => 'integer'], 'tip' => ['type' => 'string']], 'required' => ['step', 'tip']]],
                        ],
                        'required' => ['summary', 'tips'],
                    ], ['student_id' => $student->id]);
                if ($data) {
                    $roadmap->update(['summary' => $data['summary'] ?? null, 'generated_by' => 'ai']);
                    foreach ($data['tips'] ?? [] as $tip) {
                        $item = $roadmap->items()->where('sort_order', (int) ($tip['step'] ?? 0))->first();
                        $item?->update(['reason' => trim($item->reason . ' ' . ($tip['tip'] ?? ''))]);
                    }
                }
            }

            return $roadmap->fresh('items');
        });
    }

    /** Mark steps done when the learner gains a skill (course or verified qualification). */
    public function refreshForSkill(Student $student, int $skillId, int $level): void
    {
        $roadmap = $student->careerRoadmaps()->where('status', 'active')->with('items')->first();
        if (!$roadmap) {
            return;
        }
        $required = collect($roadmap->analysis?->gaps ?? [])->firstWhere('skill_id', $skillId)['required_level'] ?? 1;
        if ($level >= $required) {
            $roadmap->items()->where('skill_id', $skillId)->whereNotIn('status', ['completed', 'skipped'])
                ->update(['status' => 'completed', 'completed_at' => now()]);
        }
        if ($roadmap->items()->whereNotIn('status', ['completed', 'skipped'])->doesntExist()) {
            $roadmap->update(['status' => 'completed']);
        }
    }

    public function present(CareerRoadmap $r): array
    {
        $r->loadMissing('items.skill', 'items.training:id,name,slug', 'items.institutionCourse.institution:id,name,slug');
        $items = $r->items;

        return [
            'id' => $r->id,
            'target_title' => $r->target_title,
            'status' => $r->status,
            'summary' => $r->summary,
            'generated_by' => $r->generated_by,
            'target_date' => $r->target_date?->toDateString(),
            'skill_gap_analysis_id' => $r->skill_gap_analysis_id,
            'progress' => [
                'total' => $items->count(),
                'completed' => $items->where('status', 'completed')->count(),
                'percent' => $items->count() ? (int) round($items->where('status', 'completed')->count() / $items->count() * 100) : 0,
            ],
            'items' => $items->map(fn (CareerRoadmapItem $i) => [
                'id' => $i->id,
                'step' => $i->sort_order,
                'type' => $i->type,
                'title' => $i->title,
                'reason' => $i->reason,
                'status' => $i->status,
                'target_date' => $i->target_date?->toDateString(),
                'completed_at' => $i->completed_at?->toIso8601String(),
                'skill' => $i->skill?->present(),
                'aixx_course' => $i->training ? ['id' => $i->training->id, 'name' => $i->training->name, 'slug' => $i->training->slug] : null,
                'institution_course' => $i->institutionCourse ? [
                    'id' => $i->institutionCourse->id,
                    'title' => $i->institutionCourse->title,
                    'institution' => ['id' => $i->institutionCourse->institution->id, 'name' => $i->institutionCourse->institution->name, 'slug' => $i->institutionCourse->institution->slug],
                ] : null,
                'find_courses_api' => $i->skill_id ? "/api/skills/{$i->skill_id}/courses" : null,
            ])->values(),
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
