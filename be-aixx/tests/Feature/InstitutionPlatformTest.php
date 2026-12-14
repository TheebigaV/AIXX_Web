<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\InstitutionUser;
use App\Models\Skill;
use App\Models\StudentSkill;
use App\Models\User;

/** Phase 2 — institutions, course directory, applications, verified qualifications and Career Passport. */
class InstitutionPlatformTest extends CareerPlatformTestCase
{
    protected function registerInstitution(): array
    {
        $res = $this->postJson('/api/institution/register', [
            'institution_name' => 'Colombo Data Academy',
            'type' => 'training_centre',
            'institution_email' => 'info@cda.lk',
            'city' => 'Colombo',
            'contact_name' => 'Nimal',
            'email' => 'nimal@cda.lk',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated()->assertJsonPath('data.institution.status', 'pending');

        return [Institution::firstOrFail(), InstitutionUser::firstOrFail()];
    }

    public function test_institution_course_is_public_only_after_admin_approval(): void
    {
        [$inst, $staff] = $this->registerInstitution();
        $ih = $this->bearer($staff);
        $course = $this->postJson('/api/institution/courses', [
            'title' => 'Diploma in Data Analytics', 'qualification_name' => 'Diploma in Data Analytics', 'level' => 'diploma',
            'fees' => 150000, 'duration_months' => 6, 'delivery_mode' => 'hybrid', 'status' => 'published',
            'skills' => [['name' => 'SQL', 'level' => 4], ['name' => 'Excel', 'level' => 3]],
        ], $ih)->assertCreated()->assertJsonCount(2, 'data.skills')->json('data');

        $this->getJson('/api/institution-courses')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson("/api/institution-courses/{$course['id']}")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $admin = User::factory()->create();
        $admin->givePermissionTo(\App\Support\AdminPermissions::INSTITUTIONS);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/institutions/{$inst->id}/status", ['status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->getJson('/api/institution-courses?delivery_mode=hybrid&max_fee=200000')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/institutions/' . $inst->slug)->assertOk()->assertJsonCount(1, 'data.courses');
        $this->getJson('/api/skills/' . Skill::where('slug', 'sql')->value('id') . '/courses')->assertOk()->assertJsonPath('data.institution_courses.0.id', $course['id']);

        // learner tokens cannot use institution endpoints
        $this->getJson('/api/institution/me', $this->bearer($this->makeStudent()))->assertUnauthorized();
    }

    public function test_application_completion_verifies_qualification_and_updates_skills_and_roadmap(): void
    {
        $role = $this->dataAnalystRole();
        [$inst, $staff] = $this->registerInstitution();
        $inst->forceFill(['status' => 'approved'])->save();
        $course = $this->postJson('/api/institution/courses', [
            'title' => 'SQL Professional', 'level' => 'certificate', 'status' => 'published', 'skills' => [['skill_id' => Skill::where('slug', 'sql')->value('id'), 'level' => 4]],
        ], $this->bearer($staff))->assertCreated()->json('data');

        $student = $this->makeStudent();
        $sh = $this->bearer($student);
        $gap = $this->postJson('/api/me/skill-gap', ['job_role_id' => $role->id, 'use_ai' => false], $sh)->json('data');
        $roadmap = $this->postJson('/api/me/career-roadmap', ['skill_gap_analysis_id' => $gap['id'], 'use_ai' => false], $sh)->assertCreated()->json('data');
        $this->assertSame('institution_course', $roadmap['items'][0]['type']); // SQL step points at the institution course

        $app = $this->postJson("/api/institution-courses/{$course['id']}/apply", ['message' => 'Keen to join'], $sh)->assertCreated()->json('data');
        $this->postJson("/api/institution-courses/{$course['id']}/apply", [], $sh)->assertStatus(409);

        $ih = $this->bearer($staff);
        $this->getJson('/api/institution/applications', $ih)->assertOk()->assertJsonPath('data.data.0.applicant.id', $student->id);
        $this->postJson("/api/institution/applications/{$app['id']}/complete", [], $ih)->assertStatus(422)->assertJsonPath('code', 'not_enrolled');
        $this->patchJson("/api/institution/applications/{$app['id']}/status", ['status' => 'enrolled'], $ih)->assertStatus(422); // must be accepted first
        $this->patchJson("/api/institution/applications/{$app['id']}/status", ['status' => 'accepted'], $ih)->assertOk();
        $this->patchJson("/api/institution/applications/{$app['id']}/status", ['status' => 'enrolled'], $ih)->assertOk();
        $this->postJson("/api/institution/applications/{$app['id']}/complete", ['credential_id' => 'CDA-001'], $ih)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.certification.verification_status', 'verified');

        $this->assertSame(4, StudentSkill::where('student_id', $student->id)->where('skill_id', Skill::where('slug', 'sql')->value('id'))->value('level'));
        $sh = $this->bearer($student);
        $this->getJson('/api/me/career-roadmap', $sh)->assertOk()->assertJsonPath('data.items.0.status', 'completed');
        $this->getJson('/api/me/career-passport', $sh)->assertOk()->assertJsonPath('data.qualifications.verified.0.credential_id', 'CDA-001');
        $this->deleteJson('/api/me/certifications/' . $this->getJson('/api/me/certifications', $sh)->json('data.0.id'), [], $sh)->assertStatus(422);
    }

    public function test_self_declared_qualifications_and_passport_sharing(): void
    {
        $student = $this->makeStudent(['full_name' => 'Kamal Perera', 'phone' => '0771234567']);
        $h = $this->bearer($student);
        $cert = $this->postJson('/api/me/certifications', ['name' => 'Google Data Analytics', 'issuer' => 'Google', 'issued_at' => '2025-01-10'], $h)
            ->assertCreated()->assertJsonPath('data.verification_status', 'self_declared')->json('data');
        $this->putJson("/api/me/certifications/{$cert['id']}", ['credential_id' => 'G-1'], $h)->assertOk()->assertJsonPath('data.credential_id', 'G-1');

        $share = $this->postJson('/api/me/career-passport/share', ['expires_in_days' => 30], $h)->assertCreated()->json('data');
        $public = $this->getJson("/api/career-passport/{$share['token']}")->assertOk()
            ->assertJsonPath('data.profile.full_name', 'Kamal Perera')
            ->assertJsonPath('data.qualifications.self_declared.0.name', 'Google Data Analytics');
        $this->assertStringNotContainsString('0771234567', $public->getContent());
        $this->assertStringNotContainsString($student->email, $public->getContent());

        $this->deleteJson("/api/me/career-passport/shares/{$share['id']}", [], $h)->assertOk();
        $this->getJson("/api/career-passport/{$share['token']}")->assertNotFound();
    }

    public function test_compare_and_withdraw(): void
    {
        [$inst, $staff] = $this->registerInstitution();
        $inst->forceFill(['status' => 'approved'])->save();
        $ih = $this->bearer($staff);
        $a = $this->postJson('/api/institution/courses', ['title' => 'A', 'fees' => 90000, 'duration_months' => 12, 'status' => 'published'], $ih)->json('data.id');
        $b = $this->postJson('/api/institution/courses', ['title' => 'B', 'fees' => 120000, 'duration_months' => 6, 'status' => 'published'], $ih)->json('data.id');

        $this->getJson("/api/institution-courses/compare?ids[]={$a}&ids[]={$b}")->assertOk()
            ->assertJsonPath('data.highlights.lowest_fee_course_id', $a)
            ->assertJsonPath('data.highlights.shortest_course_id', $b);

        $h = $this->bearer($this->makeStudent());
        $app = $this->postJson("/api/institution-courses/{$a}/apply", [], $h)->json('data.id');
        $this->postJson("/api/me/applications/{$app}/withdraw", [], $h)->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->postJson("/api/institution-courses/{$a}/apply", [], $h)->assertCreated(); // can re-apply after withdrawing
    }
}
