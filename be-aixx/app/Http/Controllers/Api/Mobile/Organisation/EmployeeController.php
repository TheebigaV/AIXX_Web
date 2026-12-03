<?php

namespace App\Http\Controllers\Api\Mobile\Organisation;

use App\Http\Controllers\Api\Mobile\Career\CareerPassportController;
use App\Models\Student;
use App\Models\StudentSkill;
use App\Models\TenantDepartment;
use App\Models\TenantInvitation;
use App\Services\AssignmentStatusService;
use App\Services\Career\WorkforceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Phase 3 — HR manages employees. People join only by accepting an invitation (sent by
 * email address), so nobody is added to an organisation without their consent.
 */
class EmployeeController extends OrgController
{
    public function __construct(protected WorkforceService $workforce)
    {
    }

    /** GET /api/org/employees?department_id=&search= */
    public function index(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $rows = Student::where('tenant_id', $tenant->id)
            ->when($request->filled('department_id'), fn ($q) => $q->where('tenant_department_id', $request->integer('department_id')))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('full_name', 'like', '%' . $request->query('search') . '%')
                ->orWhere('email', 'like', '%' . $request->query('search') . '%')))
            ->withCount(['studentSkills', 'certifications'])
            ->orderBy('full_name')->paginate((int) min(100, $request->integer('per_page', 25)));
        $depts = TenantDepartment::where('tenant_id', $tenant->id)->pluck('name', 'id');
        $rows->setCollection($rows->getCollection()->map(fn (Student $s) => $this->summary($s, $depts) + [
            'skills_count' => $s->student_skills_count, 'qualifications_count' => $s->certifications_count,
        ]));

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** GET /api/org/employees/{id} — skills, education, experience, qualifications and assignment status. */
    public function show(int $id, Request $request, AssignmentStatusService $assignments): JsonResponse
    {
        $tenant = $this->tenant($request);
        $employee = Student::where('tenant_id', $tenant->id)->findOrFail($id);
        $depts = TenantDepartment::where('tenant_id', $tenant->id)->pluck('name', 'id');

        return response()->json(['success' => true, 'data' => $this->summary($employee, $depts) + CareerPassportController::careerSection($employee) + [
            'assignments' => $assignments->visibleTo($employee)->get()->map(fn ($a) => ['id' => $a->id, 'title' => $a->title, 'due_date' => $a->due_date?->toDateString()] + ['status' => $assignments->statusFor($a, $employee)['status']])->values(),
        ]]);
    }

    /** PATCH /api/org/employees/{id} — {department_id?, job_title?, role?: employee|hr_manager} */
    public function update(int $id, Request $request): JsonResponse
    {
        $hr = $this->hr($request);
        $tenant = $hr->tenant;
        $employee = Student::where('tenant_id', $tenant->id)->findOrFail($id);
        $data = $request->validate([
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('tenant_departments', 'id')->where('tenant_id', $tenant->id)],
            'job_title' => 'sometimes|nullable|string|max:255',
            'role' => ['sometimes', Rule::in(['employee', 'hr_manager'])],
        ]);
        if (($data['role'] ?? null) === 'employee' && $employee->id === $hr->id && Student::where('tenant_id', $tenant->id)->where('tenant_role', 'hr_manager')->count() === 1) {
            return response()->json(['success' => false, 'code' => 'last_hr_manager', 'message' => 'Appoint another HR manager before stepping down.'], 422);
        }
        if (array_key_exists('department_id', $data)) {
            $employee->tenant_department_id = $data['department_id'];
            $employee->department = $data['department_id'] ? TenantDepartment::find($data['department_id'])->name : null;
        }
        if (array_key_exists('job_title', $data)) {
            $employee->job_title = $data['job_title'];
        }
        if (isset($data['role'])) {
            $employee->tenant_role = $data['role'];
        }
        $employee->save();
        $this->workforce->recountDepartments($tenant);

        return response()->json(['success' => true, 'data' => $this->summary($employee, TenantDepartment::where('tenant_id', $tenant->id)->pluck('name', 'id'))]);
    }

    /** DELETE /api/org/employees/{id} — removes the person from the organisation (their own account and profile stay). */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $hr = $this->hr($request);
        $employee = Student::where('tenant_id', $hr->tenant_id)->findOrFail($id);
        if ($employee->id === $hr->id) {
            return response()->json(['success' => false, 'code' => 'cannot_remove_self', 'message' => 'You cannot remove yourself.'], 422);
        }
        $employee->update(['tenant_id' => null, 'tenant_role' => null, 'tenant_department_id' => null, 'department' => null]);
        $this->workforce->recountDepartments($hr->tenant);

        return response()->json(['success' => true, 'message' => 'Employee removed from the organisation.']);
    }

    // --- invitations --------------------------------------------------------

    /** GET /api/org/invitations?status= */
    public function invitations(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $rows = TenantInvitation::where('tenant_id', $tenant->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($i) => $i->present())->values()]);
    }

    /** POST /api/org/invitations — {email, full_name?, job_title?, department_id?, role?} */
    public function invite(Request $request): JsonResponse
    {
        $hr = $this->hr($request);
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'full_name' => 'nullable|string|max:255',
            'job_title' => 'nullable|string|max:255',
            'department_id' => ['nullable', 'integer', Rule::exists('tenant_departments', 'id')->where('tenant_id', $hr->tenant_id)],
            'role' => ['nullable', Rule::in(['employee', 'hr_manager'])],
        ]);
        $result = $this->createInvitation($hr, $data);
        if (is_string($result)) {
            return response()->json(['success' => false, 'code' => $result, 'message' => $this->skipMessage($result)], 409);
        }

        return response()->json(['success' => true, 'data' => $result->present()], 201);
    }

    /**
     * POST /api/org/invitations/bulk — multipart `file` (CSV with header: email,full_name,job_title,department)
     * or JSON {employees: [{email, full_name?, job_title?, department?}]}. Unknown departments are created.
     */
    public function bulkInvite(Request $request): JsonResponse
    {
        $hr = $this->hr($request);
        $request->validate([
            'file' => 'required_without:employees|file|mimes:csv,txt|max:2048',
            'employees' => 'required_without:file|array|max:2000',
        ]);
        $rows = $request->hasFile('file') ? $this->parseCsv($request->file('file')->getRealPath()) : $request->input('employees');
        if (count($rows) > 2000) {
            return response()->json(['success' => false, 'message' => 'At most 2,000 employees per upload.'], 422);
        }

        $created = [];
        $skipped = [];
        foreach ($rows as $i => $row) {
            $email = trim((string) ($row['email'] ?? ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped[] = ['row' => $i + 1, 'email' => $email, 'reason' => 'invalid_email'];
                continue;
            }
            $deptId = null;
            if (!empty($row['department'])) {
                $deptId = TenantDepartment::firstOrCreate(['tenant_id' => $hr->tenant_id, 'name' => trim($row['department'])], ['employees_count' => 0, 'completed_count' => 0])->id;
            }
            $result = $this->createInvitation($hr, [
                'email' => $email, 'full_name' => $row['full_name'] ?? null, 'job_title' => $row['job_title'] ?? null, 'department_id' => $deptId,
            ]);
            is_string($result) ? $skipped[] = ['row' => $i + 1, 'email' => $email, 'reason' => $result] : $created[] = $result->present();
        }

        return response()->json(['success' => true, 'data' => [
            'invited' => count($created), 'skipped' => count($skipped), 'skipped_rows' => $skipped, 'invitations' => $created,
        ]], 201);
    }

    /** DELETE /api/org/invitations/{id} */
    public function revoke(int $id, Request $request): JsonResponse
    {
        $tenant = $this->tenant($request);
        $inv = TenantInvitation::where('tenant_id', $tenant->id)->where('status', 'pending')->findOrFail($id);
        $inv->update(['status' => 'revoked', 'responded_at' => now()]);

        return response()->json(['success' => true, 'data' => $inv->present()]);
    }

    /** @return TenantInvitation|string the invitation, or a skip reason */
    protected function createInvitation(Student $hr, array $data): TenantInvitation|string
    {
        $email = mb_strtolower(trim($data['email']));
        if (Student::whereRaw('LOWER(email) = ?', [$email])->where('tenant_id', $hr->tenant_id)->exists()) {
            return 'already_member';
        }
        if (TenantInvitation::where('tenant_id', $hr->tenant_id)->where('email', $email)->where('status', 'pending')->exists()) {
            return 'already_invited';
        }

        return TenantInvitation::create([
            'tenant_id' => $hr->tenant_id,
            'tenant_department_id' => $data['department_id'] ?? null,
            'email' => $email,
            'full_name' => $data['full_name'] ?? null,
            'job_title' => $data['job_title'] ?? null,
            'role' => $data['role'] ?? 'employee',
            'token' => Str::random(48),
            'invited_by_student_id' => $hr->id,
        ]);
    }

    protected function skipMessage(string $reason): string
    {
        return ['already_member' => 'This person is already in your organisation.', 'already_invited' => 'This person already has a pending invitation.'][$reason] ?? $reason;
    }

    protected function parseCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = array_map(fn ($h) => Str::snake(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($handle) ?: []);
        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if (count(array_filter($line)) === 0) {
                continue;
            }
            $rows[] = array_combine(array_slice($header, 0, count($line)), array_slice(array_pad($line, count($header), null), 0, count($header))) ?: [];
        }
        fclose($handle);

        return $rows;
    }

    protected function summary(Student $s, $depts): array
    {
        return [
            'id' => $s->id,
            'full_name' => $s->full_name,
            'email' => $s->email,
            'job_title' => $s->job_title,
            'role' => $s->tenant_role ?? 'employee',
            'department' => $s->tenant_department_id ? ['id' => $s->tenant_department_id, 'name' => $depts[$s->tenant_department_id] ?? null] : null,
        ];
    }
}
