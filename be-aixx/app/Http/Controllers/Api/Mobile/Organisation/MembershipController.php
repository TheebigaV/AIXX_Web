<?php

namespace App\Http\Controllers\Api\Mobile\Organisation;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\TenantInvitation;
use App\Services\Career\WorkforceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Phase 3 — the employee side: see and answer invitations, view or leave the organisation. */
class MembershipController extends Controller
{
    public function __construct(protected WorkforceService $workforce)
    {
    }

    /** GET /api/me/org-invitations — pending invitations sent to the learner's email. */
    public function invitations(Request $request): JsonResponse
    {
        $rows = TenantInvitation::whereRaw('LOWER(email) = ?', [mb_strtolower($request->user()->email)])->where('status', 'pending')->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($i) => $i->present())->values()]);
    }

    /** POST /api/me/org-invitations/{id}/accept */
    public function accept(int $id, Request $request): JsonResponse
    {
        /** @var Student $student */
        $student = $request->user();
        $inv = $this->mine($id, $student);
        if ($student->tenant_id && $student->tenant_id !== $inv->tenant_id) {
            return response()->json(['success' => false, 'code' => 'already_in_organisation', 'message' => 'Leave your current organisation before joining another.'], 409);
        }

        DB::transaction(function () use ($student, $inv) {
            $student->update([
                'tenant_id' => $inv->tenant_id,
                'tenant_role' => $inv->role,
                'tenant_department_id' => $inv->tenant_department_id,
                'department' => $inv->department?->name,
                'job_title' => $inv->job_title ?? $student->job_title,
            ]);
            $inv->update(['status' => 'accepted', 'responded_at' => now()]);
            TenantInvitation::where('id', '!=', $inv->id)->whereRaw('LOWER(email) = ?', [mb_strtolower($student->email)])->where('status', 'pending')
                ->update(['status' => 'declined', 'responded_at' => now()]);
        });
        $this->workforce->recountDepartments($inv->tenant);

        return response()->json(['success' => true, 'data' => $this->membership($student->fresh())]);
    }

    /** POST /api/me/org-invitations/{id}/decline */
    public function decline(int $id, Request $request): JsonResponse
    {
        $inv = $this->mine($id, $request->user());
        $inv->update(['status' => 'declined', 'responded_at' => now()]);

        return response()->json(['success' => true, 'data' => $inv->present()]);
    }

    /** GET /api/me/organisation */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->membership($request->user())]);
    }

    /** POST /api/me/organisation/leave */
    public function leave(Request $request): JsonResponse
    {
        /** @var Student $student */
        $student = $request->user();
        if (!$student->tenant_id) {
            return response()->json(['success' => false, 'message' => 'You are not in an organisation.'], 422);
        }
        if ($student->tenant_role === 'hr_manager' && Student::where('tenant_id', $student->tenant_id)->where('tenant_role', 'hr_manager')->count() === 1
            && Student::where('tenant_id', $student->tenant_id)->count() > 1) {
            return response()->json(['success' => false, 'code' => 'last_hr_manager', 'message' => 'Appoint another HR manager before leaving.'], 422);
        }
        $tenant = $student->tenant;
        $student->update(['tenant_id' => null, 'tenant_role' => null, 'tenant_department_id' => null, 'department' => null]);
        $this->workforce->recountDepartments($tenant);

        return response()->json(['success' => true, 'message' => 'You have left the organisation.']);
    }

    protected function mine(int $id, Student $student): TenantInvitation
    {
        return TenantInvitation::whereRaw('LOWER(email) = ?', [mb_strtolower($student->email)])->where('status', 'pending')->findOrFail($id);
    }

    protected function membership(Student $s): ?array
    {
        if (!$s->tenant_id) {
            return null;
        }
        $s->loadMissing('tenant', 'tenantDepartment');

        return [
            'organisation' => ['id' => $s->tenant->id, 'name' => $s->tenant->name, 'industry' => $s->tenant->industry],
            'role' => $s->tenant_role ?? 'employee',
            'department' => $s->tenantDepartment ? ['id' => $s->tenantDepartment->id, 'name' => $s->tenantDepartment->name] : ($s->department ? ['id' => null, 'name' => $s->department] : null),
            'job_title' => $s->job_title,
        ];
    }
}
