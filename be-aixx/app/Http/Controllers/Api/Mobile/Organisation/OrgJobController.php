<?php

namespace App\Http\Controllers\Api\Mobile\Organisation;

use App\Http\Controllers\Api\Mobile\Career\JobController;
use App\Models\JobPosting;
use App\Models\Skill;
use App\Services\Career\CareerAi;
use App\Services\Career\JobRequirementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 1/3 — organisations post jobs to the AIXX job board; AI extracts the required skills. */
class OrgJobController extends OrgController
{
    public function __construct(protected JobRequirementService $requirements, protected CareerAi $ai)
    {
    }

    /** GET /api/org/jobs?status= */
    public function index(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $rows = JobPosting::where('tenant_id', $tenant->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->withCount('skills')->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($j) => JobController::summary($j) + ['skills_count' => $j->skills_count, 'requirements_status' => $j->requirements_status])->values()]);
    }

    /** POST /api/org/jobs — {title, description, ..., skills?: [{skill_id|name, required_level, importance}], extract_requirements?: bool} */
    public function store(Request $request): JsonResponse
    {
        $hr = $this->hr($request);
        $data = $this->rules($request, true);
        $job = new JobPosting(collect($data)->except(['skills', 'extract_requirements'])->all());
        $job->tenant_id = $hr->tenant_id;
        $job->company_name = $data['company_name'] ?? $hr->tenant->name;
        $job->source = 'organisation';
        $job->created_by_student_id = $hr->id;
        $job->save();
        $this->applySkills($job, $data);

        return response()->json(['success' => true, 'data' => JobController::detail($job->fresh(['skills', 'jobRole']))], 201);
    }

    /** GET /api/org/jobs/{id} */
    public function show(int $id, Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => JobController::detail($this->own($id, $request)->load(['skills', 'jobRole']))]);
    }

    /** PUT /api/org/jobs/{id} */
    public function update(int $id, Request $request): JsonResponse
    {
        $job = $this->own($id, $request);
        $data = $this->rules($request, false);
        $job->update(collect($data)->except(['skills', 'extract_requirements'])->all());
        $this->applySkills($job, $data);

        return response()->json(['success' => true, 'data' => JobController::detail($job->fresh(['skills', 'jobRole']))]);
    }

    /** DELETE /api/org/jobs/{id} — closes the posting. */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $this->own($id, $request)->update(['status' => 'closed']);

        return response()->json(['success' => true, 'message' => 'Job closed.']);
    }

    /** POST /api/org/jobs/{id}/extract-requirements — AI reads the description and sets the required skills. */
    public function extract(int $id, Request $request): JsonResponse
    {
        $job = $this->own($id, $request);
        if (!$this->requirements->extract($job)) {
            return response()->json(['success' => false, 'code' => 'ai_unavailable', 'message' => ($this->ai->lastError ?? 'AI is unavailable.') . ' You can still enter the skills manually.'], 503);
        }

        return response()->json(['success' => true, 'data' => JobController::detail($job->fresh(['skills', 'jobRole']))]);
    }

    protected function own(int $id, Request $request): JobPosting
    {
        return JobPosting::where('tenant_id', $this->tenant($request)->id)->findOrFail($id);
    }

    protected function rules(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $request->validate([
            'title' => "$req|string|max:255",
            'description' => "$req|string|max:20000",
            'company_name' => 'sometimes|nullable|string|max:255',
            'job_role_id' => 'sometimes|nullable|integer|exists:job_roles,id',
            'location' => 'sometimes|nullable|string|max:255',
            'employment_type' => ['sometimes', 'nullable', Rule::in(['full_time', 'part_time', 'contract', 'internship', 'temporary'])],
            'work_mode' => ['sometimes', 'nullable', Rule::in(['onsite', 'remote', 'hybrid'])],
            'salary_range' => 'sometimes|nullable|string|max:100',
            'source_url' => 'sometimes|nullable|url|max:500',
            'status' => ['sometimes', Rule::in(['draft', 'open', 'closed'])],
            'closes_at' => 'sometimes|nullable|date',
            'skills' => 'sometimes|array|max:30',
            'skills.*.skill_id' => 'nullable|integer|exists:skills,id',
            'skills.*.name' => 'nullable|string|max:100',
            'skills.*.required_level' => 'nullable|integer|min:1|max:5',
            'skills.*.importance' => ['nullable', Rule::in(['essential', 'desirable'])],
            'extract_requirements' => 'sometimes|boolean',
        ]);
    }

    protected function applySkills(JobPosting $job, array $data): void
    {
        if (isset($data['skills'])) {
            $sync = [];
            foreach ($data['skills'] as $s) {
                $skill = !empty($s['skill_id']) ? Skill::find($s['skill_id']) : (!empty($s['name']) ? Skill::findOrCreateByName($s['name']) : null);
                if ($skill) {
                    $sync[$skill->id] = ['required_level' => (int) ($s['required_level'] ?? 3), 'importance' => $s['importance'] ?? 'essential'];
                }
            }
            $job->skills()->sync($sync);
            $job->update(['requirements_status' => 'manual']);
        } elseif (!empty($data['extract_requirements'])) {
            $this->requirements->extract($job);
        }
    }
}
