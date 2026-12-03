<?php

namespace App\Http\Controllers\Api\Mobile\Organisation;

use App\Models\ObjectiveCompetency;
use App\Models\OrganisationObjective;
use App\Models\Skill;
use App\Models\TrainingPlan;
use App\Models\TrainingPlanItem;
use App\Services\Career\CareerAi;
use App\Services\Career\WorkforceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 3 — business objectives, required competencies, organisation skill gap and training plans. */
class ObjectiveController extends OrgController
{
    public function __construct(protected WorkforceService $workforce, protected CareerAi $ai)
    {
    }

    /** GET /api/org/objectives */
    public function index(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $rows = OrganisationObjective::where('tenant_id', $tenant->id)->withCount('competencies')->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($o) => $this->present($o) + ['competencies_count' => $o->competencies_count])->values()]);
    }

    /** POST /api/org/objectives — {title, description?, target_date?} */
    public function store(Request $request): JsonResponse
    {
        $hr = $this->hr($request);
        $data = $request->validate(['title' => 'required|string|max:255', 'description' => 'nullable|string|max:5000', 'target_date' => 'nullable|date|after:today']);
        $objective = new OrganisationObjective($data);
        $objective->tenant_id = $hr->tenant_id;
        $objective->created_by_student_id = $hr->id;
        $objective->save();

        return response()->json(['success' => true, 'data' => $this->present($objective)], 201);
    }

    /** GET /api/org/objectives/{id} */
    public function show(int $id, Request $request): JsonResponse
    {
        $objective = $this->own($id, $request);

        return response()->json(['success' => true, 'data' => $this->present($objective) + [
            'competencies' => $objective->competencies()->get()->map(fn (ObjectiveCompetency $c) => $c->present())->values(),
            'latest_plan_id' => $objective->plans()->whereIn('status', ['draft', 'approved'])->latest('id')->value('id'),
        ]]);
    }

    /** PUT /api/org/objectives/{id} */
    public function update(int $id, Request $request): JsonResponse
    {
        $objective = $this->own($id, $request);
        $objective->update($request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|nullable|string|max:5000',
            'target_date' => 'sometimes|nullable|date',
            'status' => ['sometimes', Rule::in(['draft', 'analysed', 'planned', 'completed'])],
        ]));

        return response()->json(['success' => true, 'data' => $this->present($objective->fresh())]);
    }

    /** DELETE /api/org/objectives/{id} — not allowed once a plan was approved (assignments exist). */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $objective = $this->own($id, $request);
        if ($objective->plans()->where('status', 'approved')->exists()) {
            return response()->json(['success' => false, 'code' => 'plan_approved', 'message' => 'This objective has an approved training plan; mark it completed instead.'], 422);
        }
        $objective->delete();

        return response()->json(['success' => true, 'message' => 'Objective deleted.']);
    }

    /** POST /api/org/objectives/{id}/analyse — AI suggests the competencies needed per department. */
    public function analyse(int $id, Request $request): JsonResponse
    {
        $objective = $this->own($id, $request);
        $result = $this->workforce->suggestCompetencies($objective, $this->tenant($request));
        if ($result === null) {
            return response()->json(['success' => false, 'code' => 'ai_unavailable', 'message' => ($this->ai->lastError ?? 'AI is unavailable.') . ' You can still add competencies manually.'], 503);
        }

        return response()->json(['success' => true, 'data' => $this->present($objective->fresh()) + [
            'competencies' => $result->map(fn (ObjectiveCompetency $c) => $c->present())->values(),
        ]]);
    }

    /** POST /api/org/objectives/{id}/competencies — {skill_id|skill_name, department_id?, required_level, headcount_needed, importance?, rationale?} */
    public function storeCompetency(int $id, Request $request): JsonResponse
    {
        $objective = $this->own($id, $request);
        $data = $this->competencyRules($request, $objective->tenant_id, true);
        $skill = !empty($data['skill_id']) ? Skill::find($data['skill_id']) : Skill::findOrCreateByName($data['skill_name']);
        $c = $objective->competencies()->create([
            'skill_id' => $skill->id,
            'tenant_department_id' => $data['department_id'] ?? null,
            'required_level' => $data['required_level'],
            'headcount_needed' => $data['headcount_needed'],
            'importance' => $data['importance'] ?? 'essential',
            'rationale' => $data['rationale'] ?? null,
            'source' => 'manual',
        ]);

        return response()->json(['success' => true, 'data' => $c->present()], 201);
    }

    /** PUT /api/org/objectives/{id}/competencies/{competencyId} */
    public function updateCompetency(int $id, int $competencyId, Request $request): JsonResponse
    {
        $objective = $this->own($id, $request);
        $c = $objective->competencies()->findOrFail($competencyId);
        $data = $this->competencyRules($request, $objective->tenant_id, false);
        $c->update(collect($data)->only(['required_level', 'headcount_needed', 'importance', 'rationale'])->all()
            + (array_key_exists('department_id', $data) ? ['tenant_department_id' => $data['department_id']] : []));

        return response()->json(['success' => true, 'data' => $c->fresh()->present()]);
    }

    /** DELETE /api/org/objectives/{id}/competencies/{competencyId} */
    public function destroyCompetency(int $id, int $competencyId, Request $request): JsonResponse
    {
        $this->own($id, $request)->competencies()->findOrFail($competencyId)->delete();

        return response()->json(['success' => true, 'message' => 'Competency removed.']);
    }

    /** GET /api/org/objectives/{id}/gap — organisation skill gap for this objective. */
    public function gap(int $id, Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->workforce->gap($this->own($id, $request))]);
    }

    /** POST /api/org/objectives/{id}/training-plan — {use_ai?}; builds a new draft plan (earlier drafts are superseded). */
    public function generatePlan(int $id, Request $request): JsonResponse
    {
        $objective = $this->own($id, $request);
        if ($objective->competencies()->doesntExist()) {
            return response()->json(['success' => false, 'code' => 'no_competencies', 'message' => 'Add or analyse the required competencies first.'], 422);
        }
        $plan = $this->workforce->buildPlan($objective, (bool) $request->boolean('use_ai', true));

        return response()->json(['success' => true, 'data' => $this->workforce->presentPlan($plan)], 201);
    }

    /** GET /api/org/training-plans/{planId} */
    public function plan(int $planId, Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->workforce->presentPlan($this->ownPlan($planId, $request))]);
    }

    /** PATCH /api/org/training-plans/{planId}/items/{itemId} — draft only: {due_date?, start_date?, priority?, status?: planned|removed} */
    public function updatePlanItem(int $planId, int $itemId, Request $request): JsonResponse
    {
        $plan = $this->ownPlan($planId, $request);
        if ($plan->status !== 'draft') {
            return response()->json(['success' => false, 'code' => 'plan_locked', 'message' => 'Only draft plans can be changed.'], 422);
        }
        $item = TrainingPlanItem::where('training_plan_id', $plan->id)->findOrFail($itemId);
        $item->update($request->validate([
            'start_date' => 'sometimes|nullable|date',
            'due_date' => 'sometimes|nullable|date',
            'priority' => ['sometimes', Rule::in(['high', 'medium', 'low'])],
            'status' => ['sometimes', Rule::in(['planned', 'removed'])],
        ]));

        return response()->json(['success' => true, 'data' => $this->workforce->presentPlan($plan->fresh())]);
    }

    /** POST /api/org/training-plans/{planId}/approve — creates per-employee learning assignments for AIXX courses. */
    public function approvePlan(int $planId, Request $request): JsonResponse
    {
        $plan = $this->ownPlan($planId, $request);
        if ($plan->status !== 'draft') {
            return response()->json(['success' => false, 'code' => 'plan_locked', 'message' => "This plan is already {$plan->status}."], 422);
        }
        $plan = $this->workforce->approvePlan($plan, $this->hr($request));

        return response()->json(['success' => true, 'data' => $this->workforce->presentPlan($plan)]);
    }

    protected function own(int $id, Request $request): OrganisationObjective
    {
        return OrganisationObjective::where('tenant_id', $this->tenant($request)->id)->findOrFail($id);
    }

    protected function ownPlan(int $id, Request $request): TrainingPlan
    {
        return TrainingPlan::where('tenant_id', $this->tenant($request)->id)->findOrFail($id);
    }

    protected function competencyRules(Request $request, int $tenantId, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $request->validate([
            'skill_id' => ($create ? 'required_without:skill_name' : 'prohibited') . '|nullable|integer|exists:skills,id',
            'skill_name' => ($create ? 'required_without:skill_id' : 'prohibited') . '|nullable|string|max:100',
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('tenant_departments', 'id')->where('tenant_id', $tenantId)],
            'required_level' => "$req|integer|min:1|max:5",
            'headcount_needed' => "$req|integer|min:1|max:10000",
            'importance' => ['sometimes', Rule::in(['essential', 'desirable'])],
            'rationale' => 'sometimes|nullable|string|max:1000',
        ]);
    }

    protected function present(OrganisationObjective $o): array
    {
        return [
            'id' => $o->id,
            'title' => $o->title,
            'description' => $o->description,
            'target_date' => $o->target_date?->toDateString(),
            'status' => $o->status,
            'ai_summary' => $o->ai_summary,
            'created_at' => $o->created_at?->toIso8601String(),
        ];
    }
}
