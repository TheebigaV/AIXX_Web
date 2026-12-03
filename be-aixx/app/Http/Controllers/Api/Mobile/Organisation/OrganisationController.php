<?php

namespace App\Http\Controllers\Api\Mobile\Organisation;

use App\Models\LearningAssignment;
use App\Models\Student;
use App\Models\StudentSkill;
use App\Models\Tenant;
use App\Models\TenantDepartment;
use App\Services\AssignmentStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Phase 3 — organisation self-registration, profile, departments and HR dashboard. */
class OrganisationController extends OrgController
{
    public const SIZE_BANDS = ['1-10', '11-50', '51-200', '201-1000', '1000+'];

    /** POST /api/org/register — the signed-in learner creates an organisation and becomes its HR manager. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'industry' => 'nullable|string|max:100',
            'size_band' => ['nullable', Rule::in(self::SIZE_BANDS)],
            'description' => 'nullable|string|max:5000',
            'contact_email' => 'nullable|email|max:255',
            'departments' => 'sometimes|array|max:50',
            'departments.*' => 'string|max:100',
        ]);
        /** @var Student $student */
        $student = $request->user();
        if ($student->tenant_id) {
            return response()->json(['success' => false, 'code' => 'already_in_organisation', 'message' => 'You already belong to an organisation.'], 409);
        }

        $tenant = DB::transaction(function () use ($data, $student) {
            $slug = Str::slug($data['name']);
            $tenant = Tenant::create([
                'name' => $data['name'],
                'slug' => Tenant::where('slug', $slug)->exists() ? $slug . '-' . Str::lower(Str::random(5)) : $slug,
                'contact_name' => $student->full_name,
                'contact_email' => $data['contact_email'] ?? $student->email,
                'status' => 'active',
                'industry' => $data['industry'] ?? null,
                'size_band' => $data['size_band'] ?? null,
                'description' => $data['description'] ?? null,
                'registered_by_student_id' => $student->id,
            ]);
            foreach (array_unique($data['departments'] ?? []) as $name) {
                $tenant->departments()->create(['name' => $name, 'employees_count' => 0, 'completed_count' => 0]);
            }
            $student->update(['tenant_id' => $tenant->id, 'tenant_role' => 'hr_manager']);

            return $tenant;
        });

        return response()->json(['success' => true, 'data' => $this->present($tenant->fresh())], 201);
    }

    /** GET /api/org — the HR manager's organisation. */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->present($this->tenant($request))]);
    }

    /** PUT /api/org */
    public function update(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $tenant->update($request->validate([
            'name' => 'sometimes|string|max:255',
            'industry' => 'sometimes|nullable|string|max:100',
            'size_band' => ['sometimes', 'nullable', Rule::in(self::SIZE_BANDS)],
            'description' => 'sometimes|nullable|string|max:5000',
            'contact_email' => 'sometimes|nullable|email|max:255',
            'target_completion_date' => 'sometimes|nullable|date',
        ]));

        return response()->json(['success' => true, 'data' => $this->present($tenant->fresh())]);
    }

    /** GET /api/org/dashboard */
    public function dashboard(Request $request, AssignmentStatusService $assignments): JsonResponse
    {
        $tenant = $this->tenant($request);
        $employees = Student::where('tenant_id', $tenant->id)->get(['id', 'tenant_department_id']);
        $skills = StudentSkill::whereIn('student_id', $employees->pluck('id'))->with('skill:id,name')->get();
        $active = LearningAssignment::where('tenant_id', $tenant->id)->where('is_active', true)->get();
        $statuses = $active->flatMap(fn ($a) => $assignments->targetsOf($a)->get()->map(fn ($s) => $assignments->statusFor($a, $s)['status']));

        return response()->json(['success' => true, 'data' => [
            'organisation' => $this->present($tenant),
            'employees' => $employees->count(),
            'departments' => $tenant->departments()->get(['id', 'name', 'employees_count']),
            'profiles_with_skills' => $skills->pluck('student_id')->unique()->count(),
            'top_skills' => $skills->groupBy('skill_id')->map(fn ($g) => ['skill' => $g->first()->skill?->name, 'employees' => $g->count(), 'average_level' => round($g->avg('level'), 1)])
                ->sortByDesc('employees')->take(10)->values(),
            'objectives' => $tenant->hasMany(\App\Models\OrganisationObjective::class)->get(['id', 'title', 'status', 'target_date']),
            'assignments' => [
                'active' => $active->count(),
                'completed' => $statuses->filter(fn ($s) => $s === 'completed')->count(),
                'overdue' => $statuses->filter(fn ($s) => $s === 'overdue')->count(),
                'pending' => $statuses->reject(fn ($s) => in_array($s, ['completed', 'overdue'], true))->count(),
            ],
            'pending_invitations' => \App\Models\TenantInvitation::where('tenant_id', $tenant->id)->where('status', 'pending')->count(),
        ]]);
    }

    // --- departments --------------------------------------------------------

    /** GET /api/org/departments */
    public function departments(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);

        return response()->json(['success' => true, 'data' => $tenant->departments()->orderBy('name')->get(['id', 'name', 'employees_count'])]);
    }

    /** POST /api/org/departments — {name} */
    public function storeDepartment(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('tenant_departments', 'name')->where('tenant_id', $tenant->id)]]);
        $dept = $tenant->departments()->create($data + ['employees_count' => 0, 'completed_count' => 0]);

        return response()->json(['success' => true, 'data' => $dept->only(['id', 'name', 'employees_count'])], 201);
    }

    /** PUT /api/org/departments/{id} — renaming keeps employees and assignments in step. */
    public function updateDepartment(int $id, Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $dept = TenantDepartment::where('tenant_id', $tenant->id)->findOrFail($id);
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('tenant_departments', 'name')->where('tenant_id', $tenant->id)->ignore($dept->id)]]);
        DB::transaction(function () use ($tenant, $dept, $data) {
            Student::where('tenant_id', $tenant->id)->where('tenant_department_id', $dept->id)->update(['department' => $data['name']]);
            LearningAssignment::where('tenant_id', $tenant->id)->where('department', $dept->name)->update(['department' => $data['name']]);
            $dept->update($data);
        });

        return response()->json(['success' => true, 'data' => $dept->only(['id', 'name', 'employees_count'])]);
    }

    /** DELETE /api/org/departments/{id} — only when no employees remain in it. */
    public function destroyDepartment(int $id, Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $dept = TenantDepartment::where('tenant_id', $tenant->id)->findOrFail($id);
        if (Student::where('tenant_department_id', $dept->id)->exists()) {
            return response()->json(['success' => false, 'code' => 'department_not_empty', 'message' => 'Move or remove the employees in this department first.'], 422);
        }
        $dept->delete();

        return response()->json(['success' => true, 'message' => 'Department deleted.']);
    }

    protected function present(Tenant $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'industry' => $t->industry,
            'size_band' => $t->size_band,
            'description' => $t->description,
            'contact_name' => $t->contact_name,
            'contact_email' => $t->contact_email,
            'status' => $t->status,
            'target_completion_date' => $t->target_completion_date?->toDateString(),
            'departments_count' => $t->departments()->count(),
            'employees_count' => Student::where('tenant_id', $t->id)->count(),
        ];
    }
}
