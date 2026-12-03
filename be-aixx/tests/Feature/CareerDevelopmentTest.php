<?php

namespace Tests\Feature;

use App\Models\AiGenerationRun;
use App\Models\JobPosting;
use App\Models\Skill;
use App\Models\Training;

/** Phase 1 — career profile, skill gap, roadmap and job board. */
class CareerDevelopmentTest extends CareerPlatformTestCase
{
    public function test_profile_crud_and_completeness(): void
    {
        $role = $this->dataAnalystRole();
        $h = $this->bearer($this->makeStudent());

        $this->putJson('/api/me/career-profile', ['headline' => 'Aspiring analyst', 'employment_status' => 'graduate'], $h)->assertOk();
        $edu = $this->postJson('/api/me/educations', ['institution_name' => 'University of Colombo', 'qualification' => 'BSc', 'level' => 'bachelor'], $h)->assertCreated()->json('data.id');
        $this->putJson("/api/me/educations/{$edu}", ['grade' => 'Second Upper'], $h)->assertOk()->assertJsonPath('data.grade', 'Second Upper');
        $this->postJson('/api/me/experiences', ['company' => 'ABC', 'title' => 'Intern', 'employment_type' => 'internship'], $h)->assertCreated();
        $this->postJson('/api/me/skills', ['skill_id' => Skill::where('slug', 'sql')->value('id'), 'level' => 2], $h)->assertCreated();
        $this->postJson('/api/me/skills', ['name' => 'excel', 'level' => 3], $h)->assertCreated()->assertJsonPath('data.skill.slug', 'excel'); // matched, not duplicated
        $this->postJson('/api/me/skills', ['name' => 'Power BI', 'level' => 2], $h)->assertCreated();
        $this->postJson('/api/me/career-goals', ['job_role_id' => $role->id, 'is_primary' => true], $h)->assertCreated()->assertJsonPath('data.title', 'Data Analyst');
        $this->postJson('/api/me/educations', ['level' => 'bachelor'], $h)->assertStatus(422);

        $this->getJson('/api/me/career-profile', $h)->assertOk()
            ->assertJsonPath('data.completeness.percent', 100)
            ->assertJsonCount(3, 'data.skills');
        $this->assertSame(4, Skill::count()); // Power BI added to the catalogue

        $other = $this->bearer($this->makeStudent());
        $this->putJson("/api/me/educations/{$edu}", ['grade' => 'x'], $other)->assertNotFound();
    }

    public function test_skill_gap_rules_then_ai_enrichment_and_roadmap(): void
    {
        $role = $this->dataAnalystRole();
        $student = $this->makeStudent();
        $h = $this->bearer($student);
        $this->postJson('/api/me/skills', ['skill_id' => Skill::where('slug', 'excel')->value('id'), 'level' => 3], $h);
        $this->postJson('/api/me/skills', ['skill_id' => Skill::where('slug', 'sql')->value('id'), 'level' => 2], $h);

        // Rule-based (no AI key configured)
        $gap = $this->postJson('/api/me/skill-gap', ['job_role_id' => $role->id], $h)->assertCreated()->json('data');
        $this->assertSame('skipped', $gap['ai']['status']);
        $this->assertSame(['SQL', 'Python'], array_column($gap['gaps'], 'name')); // essential first
        $this->assertSame(['Excel'], array_column($gap['matched'], 'name'));
        $this->assertSame(60, $gap['match_score']); // (2*0.5 + 2*1 + 1*0) / 5

        // With AI
        $this->enableAi(['summary' => 'Good base; strengthen SQL.', 'recommendations' => [['title' => 'Practise SQL', 'detail' => 'Daily queries', 'priority' => 'high']]]);
        $ai = $this->postJson('/api/me/skill-gap', ['job_role_id' => $role->id], $h)->assertCreated()->json('data');
        $this->assertSame('completed', $ai['ai']['status']);
        $this->assertSame('Practise SQL', $ai['ai']['recommendations'][0]['title']);
        $run = AiGenerationRun::where('kind', 'career_skill_gap')->latest('id')->first();
        $this->assertSame($student->id, $run->student_id);
        $this->assertGreaterThan(0, $run->cost_usd);

        // Roadmap: SQL has a tagged AIXX course; Python has none
        $course = Training::create(['name' => 'SQL for Analysts', 'slug' => 'sql-analysts', 'type' => 'courses', 'is_active' => true]);
        $course->skills()->attach(Skill::where('slug', 'sql')->value('id'), ['level' => 4]);
        $this->aiPayload = ['summary' => 'Two steps to analyst.', 'tips' => [['step' => 1, 'tip' => 'Start now.']]];
        $roadmap = $this->postJson('/api/me/career-roadmap', ['skill_gap_analysis_id' => $ai['id']], $h)->assertCreated()->json('data');
        $this->assertSame('ai', $roadmap['generated_by']);
        $this->assertSame(['aixx_course', 'skill'], array_column($roadmap['items'], 'type'));
        $this->assertSame($course->id, $roadmap['items'][0]['aixx_course']['id']);

        $this->patchJson("/api/me/career-roadmap/items/{$roadmap['items'][0]['id']}", ['status' => 'completed'], $h)->assertOk()->assertJsonPath('data.progress.percent', 50);
        $this->patchJson("/api/me/career-roadmap/items/{$roadmap['items'][1]['id']}", ['status' => 'skipped'], $h)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->getJson('/api/me/career-roadmap', $h)->assertOk()->assertJsonPath('data.id', $roadmap['id']);
        $this->getJson("/api/skills/{$roadmap['items'][0]['skill']['id']}/courses")->assertOk()->assertJsonPath('data.aixx_courses.0.slug', 'sql-analysts');
    }

    public function test_job_board_matches_and_saved_jobs(): void
    {
        $role = $this->dataAnalystRole();
        $job = JobPosting::create(['title' => 'Junior Analyst', 'company_name' => 'Acme', 'description' => 'SQL and Excel', 'job_role_id' => $role->id]);
        JobPosting::create(['title' => 'Old', 'company_name' => 'X', 'description' => 'y', 'status' => 'closed']);
        $h = $this->bearer($this->makeStudent());
        $this->postJson('/api/me/skills', ['skill_id' => Skill::where('slug', 'sql')->value('id'), 'level' => 4], $h);

        $this->getJson('/api/jobs?search=analyst')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson("/api/jobs/{$job->id}")->assertOk()->assertJsonPath('data.job_role.slug', 'data-analyst');
        $this->getJson('/api/me/job-matches', $h)->assertOk()->assertJsonPath('data.0.id', $job->id)->assertJsonPath('data.0.matched_skills', 1);
        $this->postJson('/api/me/skill-gap', ['job_posting_id' => $job->id, 'use_ai' => false], $h)->assertCreated()->assertJsonPath('data.target_title', 'Junior Analyst at Acme');

        $this->postJson("/api/jobs/{$job->id}/save", [], $h)->assertOk();
        $this->postJson("/api/jobs/{$job->id}/save", [], $h)->assertOk(); // idempotent
        $this->getJson('/api/me/saved-jobs', $h)->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/api/jobs/{$job->id}/save", [], $h)->assertOk();
        $this->getJson('/api/me/saved-jobs', $h)->assertJsonCount(0, 'data');
    }

    public function test_competency_analysis_needs_ai_and_a_profile(): void
    {
        $h = $this->bearer($this->makeStudent());
        $this->postJson('/api/me/competency-analysis', [], $h)->assertStatus(422)->assertJsonPath('code', 'profile_empty');
        $this->postJson('/api/me/skills', ['name' => 'Excel', 'level' => 3], $h);
        $this->postJson('/api/me/competency-analysis', [], $h)->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');

        $this->enableAi(['summary' => 'Spreadsheet skills.', 'strengths' => ['Excel'], 'development_areas' => ['SQL'], 'suggested_roles' => ['Data Analyst']]);
        $this->postJson('/api/me/competency-analysis', [], $h)->assertOk()->assertJsonPath('data.suggested_roles.0', 'Data Analyst');
    }
}
