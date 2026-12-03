<?php

namespace Tests\Feature;

use App\Models\LearningAssignment;
use App\Models\Skill;
use App\Models\Student;
use App\Models\TenantDepartment;
use App\Models\TenantInvitation;
use App\Models\Training;
use Illuminate\Http\UploadedFile;

/** Phase 3 — organisations, HR, employees, objectives, organisation gap and training plans. */
class WorkforcePlatformTest extends CareerPlatformTestCase
{
    /** HR registers "Ocean Fisheries" with IT and Marketing; returns [hr, tenantId]. */
    protected function organisation(): array
    {
        $hr = $this->makeStudent(['full_name' => 'Hema HR']);
        $this->postJson('/api/org/register', ['name' => 'Ocean Fisheries', 'industry' => 'Fisheries', 'size_band' => '201-1000', 'departments' => ['IT', 'Marketing']], $this->bearer($hr))
            ->assertCreated()->assertJsonPath('data.departments_count', 2);

        return [$hr->fresh(), $hr->fresh()->tenant_id];
    }

    protected function joinAsEmployee(Student $hr, string $dept, int $sqlLevel = 0): Student
    {
        $emp = $this->makeStudent();
        $deptId = TenantDepartment::where('tenant_id', $hr->tenant_id)->where('name', $dept)->value('id');
        $inv = $this->postJson('/api/org/invitations', ['email' => strtoupper($emp->email), 'department_id' => $deptId, 'job_title' => 'Developer'], $this->bearer($hr))->assertCreated()->json('data.id');
        $eh = $this->bearer($emp);
        $this->getJson('/api/me/org-invitations', $eh)->assertOk()->assertJsonPath('data.0.organisation.name', 'Ocean Fisheries');
        $this->postJson("/api/me/org-invitations/{$inv}/accept", [], $eh)->assertOk()->assertJsonPath('data.department.name', $dept);
        if ($sqlLevel) {
            $this->postJson('/api/me/skills', ['name' => 'SQL', 'level' => $sqlLevel], $eh)->assertCreated();
        }

        return $emp->fresh();
    }

    public function test_hr_registers_organisation_and_manages_departments_and_employees(): void
    {
        [$hr, $tenantId] = $this->organisation();
        $this->postJson('/api/org/register', ['name' => 'Second'], $this->bearer($hr))->assertStatus(409);
        $h = $this->bearer($hr);
        $this->postJson('/api/org/departments', ['name' => 'IT'], $h)->assertStatus(422); // unique per organisation
        $finance = $this->postJson('/api/org/departments', ['name' => 'Finance'], $h)->assertCreated()->json('data.id');

        $emp = $this->joinAsEmployee($hr, 'IT');
        $h = $this->bearer($hr);
        $this->getJson('/api/org/employees?department_id=' . $emp->tenant_department_id, $h)->assertOk()->assertJsonPath('data.total', 1);
        $this->patchJson("/api/org/employees/{$emp->id}", ['department_id' => $finance], $h)->assertOk()->assertJsonPath('data.department.name', 'Finance');
        $this->assertSame('Finance', $emp->fresh()->department);
        $this->assertSame(1, TenantDepartment::find($finance)->employees_count);
        $this->deleteJson("/api/org/departments/{$finance}", [], $h)->assertStatus(422)->assertJsonPath('code', 'department_not_empty');
        $this->getJson("/api/org/employees/{$emp->id}", $h)->assertOk()->assertJsonStructure(['data' => ['skills', 'education', 'qualifications', 'assignments']]);

        // employees cannot use HR endpoints; another organisation's employee is invisible
        $this->getJson('/api/org/employees', $this->bearer($emp))->assertForbidden()->assertJsonPath('code', 'not_hr_manager');
        [$otherHr] = [$this->makeStudent()];
        $this->postJson('/api/org/register', ['name' => 'Other Co'], $this->bearer($otherHr))->assertCreated();
        $this->getJson("/api/org/employees/{$emp->id}", $this->bearer($otherHr->fresh()))->assertNotFound();

        $this->deleteJson("/api/org/employees/{$emp->id}", [], $this->bearer($hr))->assertOk();
        $this->assertNull($emp->fresh()->tenant_id);
    }

    public function test_bulk_invite_from_csv(): void
    {
        [$hr] = $this->organisation();
        $csv = UploadedFile::fake()->createWithContent('staff.csv', "email,full_name,job_title,department\na@x.lk,A One,Clerk,Finance\nbad-email,B,,IT\na@x.lk,Dup,,IT\n");
        $res = $this->post('/api/org/invitations/bulk', ['file' => $csv], $this->bearer($hr))->assertCreated();
        $res->assertJsonPath('data.invited', 1)->assertJsonPath('data.skipped', 2);
        $this->assertSame(['invalid_email', 'already_invited'], array_column($res->json('data.skipped_rows'), 'reason'));
        $this->assertTrue(TenantDepartment::where('tenant_id', $hr->tenant_id)->where('name', 'Finance')->exists());
        $this->assertSame(1, TenantInvitation::count());
    }

    public function test_objective_gap_plan_and_approval_create_employee_assignments(): void
    {
        [$hr] = $this->organisation();
        $alice = $this->joinAsEmployee($hr, 'IT', 2);
        $bob = $this->joinAsEmployee($hr, 'IT', 4);
        $carol = $this->joinAsEmployee($hr, 'IT');
        $course = Training::create(['name' => 'SQL for Developers', 'slug' => 'sql-dev', 'type' => 'courses', 'is_active' => true]);
        $course->skills()->attach(Skill::where('slug', 'sql')->value('id'), ['level' => 4]);

        $h = $this->bearer($hr);
        $obj = $this->postJson('/api/org/objectives', ['title' => 'Launch e-commerce', 'target_date' => now()->addYears(2)->toDateString()], $h)->assertCreated()->json('data.id');
        $this->postJson("/api/org/objectives/{$obj}/training-plan", [], $h)->assertStatus(422)->assertJsonPath('code', 'no_competencies');
        $it = TenantDepartment::where('tenant_id', $hr->tenant_id)->where('name', 'IT')->value('id');
        $this->postJson("/api/org/objectives/{$obj}/competencies", ['skill_name' => 'SQL', 'department_id' => $it, 'required_level' => 4, 'headcount_needed' => 3], $h)->assertCreated();

        $gap = $this->getJson("/api/org/objectives/{$obj}/gap", $h)->assertOk()->json('data.competencies.0');
        $this->assertSame(1, $gap['qualified_count']); // Bob
        $this->assertSame(2, $gap['shortfall']);
        $this->assertSame([$alice->id, $carol->id], array_column($gap['recommended_trainees'], 'id')); // closest to the level first

        $plan = $this->postJson("/api/org/objectives/{$obj}/training-plan", ['use_ai' => false], $h)->assertCreated()->json('data');
        $this->assertSame(2, $plan['totals']['items']);
        $this->assertSame($course->id, $plan['items'][0]['aixx_course']['id']);
        $this->patchJson("/api/org/training-plans/{$plan['id']}/items/{$plan['items'][1]['id']}", ['status' => 'removed'], $h)->assertOk()->assertJsonPath('data.totals.items', 1);

        $this->postJson("/api/org/training-plans/{$plan['id']}/approve", [], $h)->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.totals.assigned', 1);
        $this->postJson("/api/org/training-plans/{$plan['id']}/approve", [], $h)->assertStatus(422);
        $assignment = LearningAssignment::firstOrFail();
        $this->assertSame($alice->id, $assignment->student_id);

        // only Alice sees the per-employee assignment
        $this->getJson('/api/me/assignments', $this->bearer($alice))->assertOk()->assertJsonPath('data.0.title', 'SQL for Developers');
        $this->getJson('/api/me/assignments', $this->bearer($carol))->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson("/api/org/objectives/{$obj}", [], $this->bearer($hr))->assertStatus(422)->assertJsonPath('code', 'plan_approved');
        $this->getJson('/api/org/dashboard', $this->bearer($hr))->assertOk()->assertJsonPath('data.employees', 4)->assertJsonPath('data.assignments.active', 1);
    }

    public function test_ai_suggests_competencies_and_extracts_job_requirements(): void
    {
        [$hr] = $this->organisation();
        $h = $this->bearer($hr);
        $obj = $this->postJson('/api/org/objectives', ['title' => 'Launch e-commerce'], $h)->json('data.id');
        $this->postJson("/api/org/objectives/{$obj}/analyse", [], $h)->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');

        $this->enableAi(['summary' => 'Digital skills needed.', 'competencies' => [
            ['department' => 'it', 'skill' => 'Cybersecurity', 'category' => 'IT', 'required_level' => 3, 'headcount_needed' => 2, 'importance' => 'essential', 'rationale' => 'Protect payments'],
            ['department' => null, 'skill' => 'Digital Marketing', 'required_level' => 7, 'headcount_needed' => 1, 'importance' => 'desirable', 'rationale' => 'Reach buyers'],
        ]]);
        $res = $this->postJson("/api/org/objectives/{$obj}/analyse", [], $h)->assertOk()->assertJsonPath('data.status', 'analysed')->assertJsonCount(2, 'data.competencies');
        $this->assertSame('IT', $res->json('data.competencies.0.department.name')); // matched case-insensitively
        $this->assertSame(5, $res->json('data.competencies.1.required_level'));     // clamped to 1-5

        $this->aiPayload = ['summary' => 'Needs SQL.', 'skills' => [['name' => 'SQL', 'required_level' => 3, 'importance' => 'essential']]];
        $job = $this->postJson('/api/org/jobs', ['title' => 'Web Developer', 'description' => 'Build our shop with SQL.', 'extract_requirements' => true], $h)
            ->assertCreated()->assertJsonPath('data.company_name', 'Ocean Fisheries')
            ->assertJsonPath('data.requirements.status', 'extracted')
            ->assertJsonPath('data.requirements.skills.0.name', 'SQL')->json('data');
        $this->getJson('/api/jobs')->assertOk()->assertJsonPath('data.data.0.id', $job['id']);
    }
}
