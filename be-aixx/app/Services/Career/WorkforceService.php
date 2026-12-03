<?php

namespace App\Services\Career;

use App\Models\LearningAssignment;
use App\Models\ObjectiveCompetency;
use App\Models\OrganisationObjective;
use App\Models\Skill;
use App\Models\Student;
use App\Models\StudentSkill;
use App\Models\Tenant;
use App\Models\TenantDepartment;
use App\Models\TrainingPlan;
use App\Models\TrainingPlanItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3 — organisation skill-gap analysis and training plans. The gap and the plan are
 * rule-based (explainable, always available); AI suggests competencies for an objective
 * and writes plan summaries when a provider is configured.
 */
class WorkforceService
{
    public function __construct(protected CareerAi $ai, protected CourseFinder $courses)
    {
    }

    public function recountDepartments(Tenant $tenant): void
    {
        foreach ($tenant->departments()->get() as $d) {
            $d->update(['employees_count' => Student::where('tenant_id', $tenant->id)->where('tenant_department_id', $d->id)->count()]);
        }
    }

    /** AI-suggested competencies for an objective; replaces earlier AI suggestions, keeps manual ones. */
    public function suggestCompetencies(OrganisationObjective $objective, Tenant $tenant): ?Collection
    {
        $departments = $tenant->departments()->get();
        $headcount = $departments->mapWithKeys(fn ($d) => [$d->name => $d->employees_count]);
        $data = $this->ai->json(CareerAi::KIND_WORKFORCE_COMPETENCIES,
            "Organisation: {$tenant->name}" . ($tenant->industry ? " ({$tenant->industry})" : '') . "\n"
            . "Objective: {$objective->title}" . ($objective->target_date ? " by {$objective->target_date->toDateString()}" : '') . "\n"
            . ($objective->description ? "Details: {$objective->description}\n" : '')
            . 'Departments and headcount: ' . json_encode($headcount) . "\n"
            . 'List the competencies the organisation needs to achieve this objective, per existing department where possible '
            . '(use the exact department names; use null for organisation-wide). For each: skill name (short, standard wording), '
            . 'required proficiency level 1-5, how many people need it, essential or desirable, and a one-sentence rationale. Max 25 items.', [
                'type' => 'object',
                'properties' => [
                    'summary' => ['type' => 'string'],
                    'competencies' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'department' => ['type' => 'string', 'nullable' => true],
                            'skill' => ['type' => 'string'],
                            'category' => ['type' => 'string'],
                            'required_level' => ['type' => 'integer'],
                            'headcount_needed' => ['type' => 'integer'],
                            'importance' => ['type' => 'string', 'enum' => ['essential', 'desirable']],
                            'rationale' => ['type' => 'string'],
                        ],
                        'required' => ['skill', 'required_level', 'headcount_needed', 'importance', 'rationale'],
                    ]],
                ],
                'required' => ['summary', 'competencies'],
            ], ['tenant_id' => $tenant->id]);

        if (!$data) {
            return null;
        }

        return DB::transaction(function () use ($data, $objective, $departments) {
            $objective->competencies()->where('source', 'ai')->delete();
            $byName = $departments->keyBy(fn ($d) => mb_strtolower($d->name));
            foreach (array_slice($data['competencies'] ?? [], 0, 25) as $c) {
                if (empty($c['skill'])) {
                    continue;
                }
                $skill = Skill::findOrCreateByName($c['skill'], $c['category'] ?? null, 'ai');
                $objective->competencies()->create([
                    'tenant_department_id' => $byName[mb_strtolower((string) ($c['department'] ?? ''))]->id ?? null,
                    'skill_id' => $skill->id,
                    'required_level' => max(1, min(5, (int) $c['required_level'])),
                    'headcount_needed' => max(1, min(10000, (int) $c['headcount_needed'])),
                    'importance' => ($c['importance'] ?? '') === 'desirable' ? 'desirable' : 'essential',
                    'source' => 'ai',
                    'rationale' => $c['rationale'] ?? null,
                ]);
            }
            $objective->update(['status' => 'analysed', 'ai_summary' => $data['summary'] ?? null]);

            return $objective->competencies()->get();
        });
    }

    /** Per competency: who already qualifies, the shortfall, and the employees closest to the level (to train first). */
    public function gap(OrganisationObjective $objective): array
    {
        $rows = [];
        $totals = ['competencies' => 0, 'fully_covered' => 0, 'people_to_train' => 0];
        foreach ($objective->competencies()->with('skill', 'department:id,name')->get() as $c) {
            $pool = Student::where('tenant_id', $objective->tenant_id)
                ->when($c->tenant_department_id, fn ($q) => $q->where('tenant_department_id', $c->tenant_department_id))
                ->get(['id', 'full_name', 'job_title', 'tenant_department_id']);
            $levels = StudentSkill::whereIn('student_id', $pool->pluck('id'))->where('skill_id', $c->skill_id)->pluck('level', 'student_id');
            $qualified = $pool->filter(fn ($e) => ($levels[$e->id] ?? 0) >= $c->required_level);
            $shortfall = max(0, $c->headcount_needed - $qualified->count());
            $candidates = $pool->reject(fn ($e) => ($levels[$e->id] ?? 0) >= $c->required_level)
                ->sortByDesc(fn ($e) => $levels[$e->id] ?? 0)->take($shortfall)
                ->map(fn ($e) => ['id' => $e->id, 'full_name' => $e->full_name, 'job_title' => $e->job_title, 'current_level' => (int) ($levels[$e->id] ?? 0)])->values();

            $rows[] = $c->present() + [
                'available_employees' => $pool->count(),
                'qualified_count' => $qualified->count(),
                'shortfall' => $shortfall,
                'external_hiring_needed' => max(0, $shortfall - $candidates->count()),
                'recommended_trainees' => $candidates,
            ];
            $totals['competencies']++;
            $totals['fully_covered'] += $shortfall === 0 ? 1 : 0;
            $totals['people_to_train'] += $candidates->count();
        }

        return ['objective_id' => $objective->id, 'totals' => $totals, 'competencies' => $rows];
    }

    public function buildPlan(OrganisationObjective $objective, bool $useAi = true): TrainingPlan
    {
        $gap = $this->gap($objective);

        return DB::transaction(function () use ($objective, $gap, $useAi) {
            $objective->plans()->where('status', 'draft')->update(['status' => 'superseded']);
            $plan = TrainingPlan::create(['organisation_objective_id' => $objective->id, 'tenant_id' => $objective->tenant_id]);

            $end = $objective->target_date ? Carbon::parse($objective->target_date) : now()->addYear();
            $days = max(30, now()->diffInDays($end));
            $ordered = collect($gap['competencies'])->sortByDesc(fn ($c) => $c['importance'] === 'essential')->values();
            $wave = 0;
            foreach ($ordered as $c) {
                $skill = Skill::find($c['skill']['id']);
                $aixx = $this->courses->aixxCourses($skill, 1)->first();
                $inst = $aixx ? null : $this->courses->institutionCourses($skill, 1)->first();
                // Essential skills start first; each wave starts a little later and lasts about half the window.
                $start = now()->addDays((int) min($days * 0.5, $wave * 14))->toDateString();
                $due = now()->addDays((int) min($days, $wave * 14 + $days * 0.5))->toDateString();
                foreach ($c['recommended_trainees'] as $t) {
                    TrainingPlanItem::create([
                        'training_plan_id' => $plan->id,
                        'student_id' => $t['id'],
                        'skill_id' => $skill->id,
                        'training_id' => $aixx?->id,
                        'institution_course_id' => $inst?->id,
                        'title' => $aixx?->name ?? $inst?->title ?? "Develop {$skill->name}",
                        'priority' => $c['importance'] === 'essential' ? 'high' : 'medium',
                        'start_date' => $start,
                        'due_date' => $due,
                        'reason' => "Needed at level {$c['required_level']} for \"{$objective->title}\"; currently level {$t['current_level']}.",
                    ]);
                }
                $wave++;
            }

            if ($useAi && $plan->items()->exists()) {
                $data = $this->ai->json(CareerAi::KIND_WORKFORCE_PLAN, "Objective: {$objective->title} by {$end->toDateString()}.\n"
                    . 'Gap analysis totals: ' . json_encode($gap['totals']) . "\n"
                    . 'Competency shortfalls: ' . json_encode(collect($gap['competencies'])->map(fn ($c) => [
                        'skill' => $c['skill']['name'], 'department' => $c['department']['name'] ?? 'organisation-wide',
                        'shortfall' => $c['shortfall'], 'to_train' => count($c['recommended_trainees']), 'external_hiring_needed' => $c['external_hiring_needed'],
                    ])) . "\nWrite a concise executive summary (max 120 words) of the training plan for HR: priorities, timeline and any hiring needs.", [
                        'type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary'],
                    ], ['tenant_id' => $objective->tenant_id]);
                if ($data) {
                    $plan->update(['summary' => $data['summary'] ?? null, 'generated_by' => 'ai']);
                }
            }
            $objective->update(['status' => 'planned']);

            return $plan->fresh();
        });
    }

    /** Approve a draft plan: every item with an AIXX course becomes a mandatory, per-employee learning assignment. */
    public function approvePlan(TrainingPlan $plan, Student $hr): TrainingPlan
    {
        return DB::transaction(function () use ($plan, $hr) {
            foreach ($plan->items()->where('status', 'planned')->whereNotNull('training_id')->get() as $item) {
                $assignment = LearningAssignment::create([
                    'tenant_id' => $plan->tenant_id,
                    'student_id' => $item->student_id,
                    'training_id' => $item->training_id,
                    'title' => $item->title,
                    'description' => $item->reason,
                    'due_date' => $item->due_date,
                    'is_mandatory' => true,
                    'is_active' => true,
                    'content_owner' => $hr->full_name,
                ]);
                $item->update(['status' => 'assigned', 'learning_assignment_id' => $assignment->id]);
            }
            $plan->update(['status' => 'approved', 'approved_at' => now(), 'approved_by_student_id' => $hr->id]);

            return $plan->fresh();
        });
    }

    public function presentPlan(TrainingPlan $plan): array
    {
        $plan->loadMissing('items.employee:id,full_name,job_title,tenant_department_id', 'items.skill', 'items.training:id,name,slug', 'items.institutionCourse.institution');
        $items = $plan->items->where('status', '!=', 'removed');
        $deptNames = TenantDepartment::where('tenant_id', $plan->tenant_id)->pluck('name', 'id');

        return [
            'id' => $plan->id,
            'objective_id' => $plan->organisation_objective_id,
            'status' => $plan->status,
            'summary' => $plan->summary,
            'generated_by' => $plan->generated_by,
            'approved_at' => $plan->approved_at?->toIso8601String(),
            'totals' => [
                'items' => $items->count(),
                'employees' => $items->pluck('student_id')->unique()->count(),
                'with_aixx_course' => $items->whereNotNull('training_id')->count(),
                'with_institution_course' => $items->whereNotNull('institution_course_id')->count(),
                'assigned' => $items->where('status', 'assigned')->count(),
            ],
            'items' => $items->map(fn (TrainingPlanItem $i) => [
                'id' => $i->id,
                'employee' => $i->employee ? ['id' => $i->employee->id, 'full_name' => $i->employee->full_name, 'job_title' => $i->employee->job_title, 'department' => $deptNames[$i->employee->tenant_department_id] ?? null] : null,
                'skill' => $i->skill?->present(),
                'title' => $i->title,
                'aixx_course' => $i->training ? ['id' => $i->training->id, 'name' => $i->training->name, 'slug' => $i->training->slug] : null,
                'institution_course' => $i->institutionCourse?->summary(),
                'priority' => $i->priority,
                'start_date' => $i->start_date?->toDateString(),
                'due_date' => $i->due_date?->toDateString(),
                'reason' => $i->reason,
                'status' => $i->status,
                'learning_assignment_id' => $i->learning_assignment_id,
            ])->values(),
        ];
    }
}
