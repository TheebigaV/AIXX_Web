<?php

namespace App\Services\Career;

use App\Models\JobPosting;
use App\Models\JobRole;
use App\Models\SkillGapAnalysis;
use App\Models\Student;
use Illuminate\Support\Collection;

/**
 * Compares a learner's skills with a target role or job posting. The comparison is
 * rule-based (so it always works and is explainable); AI only adds a summary and advice.
 */
class SkillGapService
{
    public function __construct(protected CareerAi $ai)
    {
    }

    /** @param Collection $requirements [{skill_id, name, required_level, importance}] */
    public function compare(Student $student, Collection $requirements): array
    {
        $mine = $student->studentSkills()->get()->keyBy('skill_id');
        $matched = [];
        $gaps = [];
        $earned = 0.0;
        $possible = 0.0;

        foreach ($requirements as $r) {
            $weight = $r['importance'] === 'essential' ? 2 : 1;
            $current = (int) ($mine[$r['skill_id']]->level ?? 0);
            $row = $r + ['current_level' => $current];
            $possible += $weight;
            $earned += $weight * min(1, $current / max(1, $r['required_level']));
            if ($current >= $r['required_level']) {
                $matched[] = $row;
            } else {
                $gaps[] = $row + ['level_gap' => $r['required_level'] - $current];
            }
        }

        usort($gaps, fn ($a, $b) => [$b['importance'] === 'essential', $b['level_gap']] <=> [$a['importance'] === 'essential', $a['level_gap']]);

        return [
            'match_score' => $possible > 0 ? (int) round($earned / $possible * 100) : 0,
            'matched' => array_values($matched),
            'gaps' => array_values($gaps),
        ];
    }

    public function requirementsForRole(JobRole $role): Collection
    {
        return $role->skills()->get()->map(fn ($s) => [
            'skill_id' => $s->id, 'name' => $s->name, 'required_level' => (int) $s->pivot->required_level, 'importance' => $s->pivot->importance,
        ]);
    }

    public function requirementsForPosting(JobPosting $job): Collection
    {
        $skills = $job->skills()->get();
        if ($skills->isEmpty() && $job->jobRole) {
            return $this->requirementsForRole($job->jobRole);
        }

        return $skills->map(fn ($s) => [
            'skill_id' => $s->id, 'name' => $s->name, 'required_level' => (int) $s->pivot->required_level, 'importance' => $s->pivot->importance,
        ]);
    }

    public function analyse(Student $student, string $targetTitle, Collection $requirements, ?JobRole $role = null, ?JobPosting $job = null, bool $useAi = true): SkillGapAnalysis
    {
        $result = $this->compare($student, $requirements);
        $analysis = SkillGapAnalysis::create([
            'student_id' => $student->id,
            'job_role_id' => $role?->id,
            'job_posting_id' => $job?->id,
            'target_title' => $targetTitle,
        ] + $result);

        if ($useAi) {
            $this->enrich($analysis, $student);
        }

        return $analysis;
    }

    protected function enrich(SkillGapAnalysis $analysis, Student $student): void
    {
        $profile = ProfileSnapshot::for($student);
        $data = $this->ai->json(CareerAi::KIND_SKILL_GAP, "Target: {$analysis->target_title}\n"
            . 'Learner profile: ' . json_encode($profile) . "\n"
            . 'Matched skills: ' . json_encode($analysis->matched) . "\n"
            . 'Skill gaps (most important first): ' . json_encode($analysis->gaps) . "\n"
            . "Match score: {$analysis->match_score}/100.\n"
            . 'Write a short summary of readiness for the target and up to 6 prioritised, practical recommendations '
            . 'to close the gaps (skills to practise, kinds of courses or certifications to pursue, experience to gain).', [
                'type' => 'object',
                'properties' => [
                    'summary' => ['type' => 'string'],
                    'recommendations' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'detail' => ['type' => 'string'],
                            'priority' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                        ],
                        'required' => ['title', 'detail', 'priority'],
                    ]],
                ],
                'required' => ['summary', 'recommendations'],
            ], ['student_id' => $student->id]);

        $analysis->update($data
            ? ['ai_summary' => $data['summary'] ?? null, 'ai_recommendations' => $data['recommendations'] ?? [], 'ai_status' => 'completed']
            : ['ai_status' => $this->ai->available() ? 'failed' : 'skipped', 'ai_error' => $this->ai->lastError]);
    }

    public function present(SkillGapAnalysis $a): array
    {
        return [
            'id' => $a->id,
            'target_title' => $a->target_title,
            'job_role_id' => $a->job_role_id,
            'job_posting_id' => $a->job_posting_id,
            'match_score' => $a->match_score,
            'matched' => $a->matched ?? [],
            'gaps' => $a->gaps ?? [],
            'ai' => ['status' => $a->ai_status, 'summary' => $a->ai_summary, 'recommendations' => $a->ai_recommendations ?? [], 'error' => $a->ai_error],
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }
}
