<?php

namespace Tests\Feature;

use App\Models\CertificationAttemptItem;
use App\Models\ModuleQuizAttemptItem;
use App\Models\Student;
use App\Models\Training;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use App\Models\User;
use Database\Seeders\AircraftLoadControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 1 question-bank rules: module quiz attempts (subset, least-seen first, shuffled options),
 * question quality fields (per-option explanations, difficulty, references, publication status),
 * configurable module pass mark and the certification attempt limit with admin grants.
 */
class ModuleQuizAndAttemptLimitTest extends TestCase
{
    use RefreshDatabase;

    protected const SLUG = 'aircraft-load-control-level-1';

    protected Training $training;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AircraftLoadControlSeeder::class);
        $this->training = Training::where('slug', self::SLUG)->firstOrFail();
    }

    protected function makeStudent(): Student
    {
        return Student::create([
            'uuid' => (string) Str::uuid(),
            'registration_id' => 'AIXX-ALM-' . random_int(1000, 9999),
            'full_name' => 'Jane Doe',
            'email' => Str::random(8) . '@example.com',
            'password' => bcrypt('secret123'),
        ]);
    }

    protected function bearer(Student $student): array
    {
        return ['Authorization' => 'Bearer ' . $student->createToken('mobile')->plainTextToken, 'Accept' => 'application/json'];
    }

    protected function module(int $index): TrainingModule
    {
        return $this->training->modules()->where('module_index', $index)->first();
    }

    /** Displayed letters for an attempt's questions: correct ones, or all wrong. */
    protected function moduleAnswers(int $attemptId, bool $correct = true): array
    {
        return ModuleQuizAttemptItem::where('module_quiz_attempt_id', $attemptId)->with('question')->get()
            ->mapWithKeys(function ($i) use ($correct) {
                $right = $i->question->correct_answer;
                $letter = $correct
                    ? array_search($right, $i->options_mapping, true)
                    : collect($i->options_mapping)->search(fn ($original) => $original !== $right);
                return [(string) $i->training_question_id => $letter];
            })->all();
    }

    public function test_module_quiz_attempt_serves_a_subset_and_rotates_unseen_questions(): void
    {
        $this->training->update(['module_quiz_question_count' => 4]);
        $headers = $this->bearer($this->makeStudent());
        $url = '/api/courses/' . self::SLUG . '/modules/1/quiz/attempts';

        $this->getJson('/api/courses/' . self::SLUG . '/modules/1/lesson')->assertJsonPath('data.quiz_attempts_url', $url);
        $this->postJson($url)->assertUnauthorized();

        $start = $this->postJson($url, [], $headers)
            ->assertCreated()
            ->assertJsonPath('resumed', false)
            ->assertJsonPath('data.total_questions', 4)
            ->assertJsonPath('data.bank_size', 6)
            ->assertJsonPath('data.pass_mark', 70)
            ->assertJsonPath('data.module_index', 1)
            ->assertJsonCount(4, 'data.questions');
        $firstId = $start->json('data.id');
        $question = $start->json('data.questions.0');
        foreach (['correct_option', 'explanation', 'option_explanations', 'selected_option'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $question);
        }

        // Starting again resumes the open attempt
        $this->postJson($url, [], $headers)->assertOk()->assertJsonPath('resumed', true)->assertJsonPath('data.id', $firstId);

        $answers = $this->moduleAnswers($firstId);
        $result = $this->postJson("/api/module-quiz/attempts/$firstId/submit", ['answers' => $answers + ['999999' => 'A']], $headers)
            ->assertOk()
            ->assertJsonPath('already_completed', false)
            ->assertJsonPath('ignored_question_ids', [999999])
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.score', 100)
            ->assertJsonPath('data.passed', true)
            ->assertJsonPath('data.module_progress.passed', true)
            ->assertJsonPath('data.module_progress.best_score', 100)
            ->assertJsonPath('data.next_module.module_index', 2)
            ->assertJsonPath('data.next_module.unlocked', true);
        $this->assertNotNull($result->json('data.questions.0.correct_option'));
        $this->assertArrayHasKey('references', $result->json('data.questions.0'));

        // Idempotent: a completed attempt keeps its result
        $this->postJson("/api/module-quiz/attempts/$firstId/submit", ['answers' => []], $headers)
            ->assertOk()->assertJsonPath('already_completed', true)->assertJsonPath('data.score', 100);

        // The module counts as passed for the curriculum and certification eligibility
        $this->getJson('/api/courses/' . self::SLUG . '/assessment/blueprint', $headers)->assertJsonPath('data.eligibility.modules_completed', 1);

        // The retake serves the 2 questions not yet seen before repeating any
        $retry = $this->postJson($url, [], $headers)->assertCreated();
        $seen = collect(array_keys($answers))->map(fn ($id) => (int) $id);
        $this->assertCount(2, collect($retry->json('data.questions'))->pluck('question_id')->diff($seen));

        // A failed retake never undoes the earlier pass
        $retryId = $retry->json('data.id');
        $this->postJson("/api/module-quiz/attempts/$retryId/submit", ['answers' => $this->moduleAnswers($retryId, false)], $headers)
            ->assertOk()
            ->assertJsonPath('data.score', 0)
            ->assertJsonPath('data.passed', false)
            ->assertJsonPath('data.module_progress.passed', true)
            ->assertJsonPath('data.module_progress.attempts', 2);

        $this->getJson($url, $headers)->assertOk()->assertJsonPath('count', 2)->assertJsonPath('data.0.id', $retryId);
        $this->getJson("/api/module-quiz/attempts/$firstId", $headers)->assertOk()->assertJsonPath('data.questions.0.is_correct', true);

        // Attempts are private to their owner
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/module-quiz/attempts/$firstId", $this->bearer($this->makeStudent()))->assertNotFound();

        // The last module has no next module
        $this->app['auth']->forgetGuards();
        $other = $this->bearer($this->makeStudent());
        $last = $this->postJson('/api/courses/' . self::SLUG . '/modules/12/quiz/attempts', [], $other)->assertCreated()->json('data.id');
        $this->postJson("/api/module-quiz/attempts/$last/submit", ['answers' => $this->moduleAnswers($last)], $other)->assertJsonPath('data.next_module', null);
    }

    public function test_question_quality_fields_follow_shuffled_letters_and_drafts_are_hidden(): void
    {
        $questions = $this->module(1)->questions()->orderBy('id')->get();
        $q = $questions[0];
        $q->update([
            'option_explanations' => ['A' => 'Why A', 'B' => 'Why B', 'C' => 'Why C', 'D' => 'Why D'],
            'difficulty' => 'medium',
            'question_references' => [['title' => 'AIXX Load Control Level 1 curriculum', 'section' => 'Module 1']],
        ]);
        $questions[1]->update(['status' => 'draft']);

        $headers = $this->bearer($this->makeStudent());
        $start = $this->postJson('/api/courses/' . self::SLUG . '/modules/1/quiz/attempts', [], $headers)
            ->assertCreated()
            ->assertJsonPath('data.total_questions', 5)
            ->assertJsonPath('data.bank_size', 5);
        $this->assertNotContains($questions[1]->id, collect($start->json('data.questions'))->pluck('question_id'));

        $id = $start->json('data.id');
        $result = $this->postJson("/api/module-quiz/attempts/$id/submit", ['answers' => $this->moduleAnswers($id)], $headers)->assertOk();
        $row = collect($result->json('data.questions'))->firstWhere('question_id', $q->id);
        $mapping = ModuleQuizAttemptItem::where('module_quiz_attempt_id', $id)->where('training_question_id', $q->id)->value('options_mapping');

        $this->assertSame('medium', $row['difficulty']);
        $this->assertSame('AIXX Load Control Level 1 curriculum', $row['references'][0]['title']);
        $this->assertSame($q->competency_tag, $row['competency_tag']);
        foreach ($mapping as $display => $original) {
            $this->assertSame("Why {$original}", $row['option_explanations'][$display]);
        }
        $this->assertSame("Why {$q->correct_answer}", $row['option_explanations'][$row['correct_option']]);

        // The legacy module endpoint and submit-quiz also skip drafts and return the quality fields
        $this->getJson('/api/courses/' . self::SLUG . '/modules/1')->assertJsonPath('total_questions', 5);
        $legacy = $this->postJson('/api/courses/' . self::SLUG . '/modules/1/submit-quiz', ['answers' => [(string) $q->id => $q->correct_answer]], $headers)
            ->assertOk()
            ->assertJsonPath('total_questions', 5)
            ->assertJsonPath('pass_mark', 70)
            ->assertJsonPath('next_module.module_index', 2);
        $legacyRow = collect($legacy->json('results'))->firstWhere('question_id', $q->id);
        $this->assertSame('Why A', $legacyRow['option_explanations']['A']);
        $this->assertSame('medium', $legacyRow['difficulty']);

        // Drafts never reach the certification blueprint pool either
        $this->getJson('/api/courses/' . self::SLUG . '/assessment/blueprint')->assertJsonPath('data.topics.0.pool_size', 5);
    }

    public function test_legacy_quiz_uses_course_pass_mark_and_real_module_count(): void
    {
        $this->training->update(['module_quiz_pass_mark' => 100]);
        $student = $this->makeStudent();
        $headers = $this->bearer($student);
        $questions = $this->module(5)->questions;
        $answers = $questions->mapWithKeys(fn ($q) => [(string) $q->id => $q->correct_answer])->all();
        $answers[array_key_first($answers)] = $questions->first()->correct_answer === 'A' ? 'B' : 'A';

        $this->postJson('/api/courses/' . self::SLUG . '/modules/5/submit-quiz', ['answers' => $answers], $headers)
            ->assertOk()
            ->assertJsonPath('pass_mark', 100)
            ->assertJsonPath('passed', false)
            ->assertJsonPath('next_module.module_index', 6); // previously null after module 5

        $answers = $questions->mapWithKeys(fn ($q) => [(string) $q->id => $q->correct_answer])->all();
        $this->postJson('/api/courses/' . self::SLUG . '/modules/5/submit-quiz', ['answers' => $answers], $headers)->assertJsonPath('passed', true);

        $entry = collect($student->fresh()->enrolled_courses)->firstWhere('course_id', self::SLUG);
        $this->assertSame(12, $entry['total_modules']);
        $this->assertEquals(8, $entry['progress_percentage']); // 1 of 12, not 1 of 5
        $this->assertSame('In Progress', $entry['status']);
    }

    public function test_certification_attempt_limit_and_admin_grant(): void
    {
        $slug = self::SLUG;
        $student = $this->makeStudent();
        $headers = $this->bearer($student);

        $this->getJson("/api/courses/$slug/assessment/blueprint")->assertJsonPath('data.max_attempts', 3);

        // Admin lowers the limit to 2
        Sanctum::actingAs(User::factory()->create(), ['*'], 'sanctum');
        $this->putJson("/api/admin/trainings/{$this->training->id}/blueprint", ['max_attempts' => 2])->assertOk()->assertJsonPath('data.max_attempts', 2);
        $this->putJson("/api/admin/trainings/{$this->training->id}/blueprint", ['pass_mark' => 75])->assertOk()->assertJsonPath('data.max_attempts', 2);
        $this->app['auth']->forgetGuards();

        $this->postJson("/api/courses/$slug/acknowledge", ['accepted' => true], $headers)->assertOk();
        foreach (range(1, 12) as $i) {
            $module = $this->module($i);
            $answers = $module->questions->mapWithKeys(fn ($q) => [(string) $q->id => $q->correct_answer])->all();
            $this->postJson("/api/courses/$slug/modules/$i/submit-quiz", ['answers' => $answers], $headers)->assertJsonPath('passed', true);
        }

        $this->getJson("/api/courses/$slug/assessment/blueprint", $headers)
            ->assertJsonPath('data.eligibility.attempts_used', 0)
            ->assertJsonPath('data.eligibility.attempts_allowed', 2)
            ->assertJsonPath('data.eligibility.attempts_remaining', 2);

        // Two failed attempts (no answers = 0%)
        foreach ([1, 2] as $n) {
            $id = $this->postJson("/api/courses/$slug/certification/attempts", [], $headers)->assertCreated()->json('data.id');
            $this->postJson("/api/certification/attempts/$id/complete", [], $headers)->assertOk()->assertJsonPath('data.passed', false);
        }

        $this->getJson("/api/courses/$slug/assessment/blueprint", $headers)
            ->assertJsonPath('data.eligibility.attempts_used', 2)
            ->assertJsonPath('data.eligibility.attempts_remaining', 0)
            ->assertJsonPath('data.eligibility.can_start', false)
            ->assertJsonPath('data.eligibility.blocked_reason', 'attempt_limit_reached');
        $this->postJson("/api/courses/$slug/certification/attempts", [], $headers)
            ->assertStatus(403)
            ->assertJsonPath('code', 'attempt_limit_reached')
            ->assertJsonPath('attempts_used', 2)
            ->assertJsonPath('attempts_allowed', 2)
            ->assertJsonPath('attempts_remaining', 0);

        // An admin grants one more attempt, with a recorded reason
        Sanctum::actingAs(User::factory()->create(), ['*'], 'sanctum');
        $grants = "/api/admin/trainings/{$this->training->id}/certification-attempt-grants";
        $this->postJson($grants, ['student_id' => $student->id, 'extra_attempts' => 1])->assertStatus(422); // reason required
        $this->postJson($grants, ['student_id' => $student->id, 'extra_attempts' => 1, 'reason' => 'Completed remedial review with SME'])
            ->assertCreated()
            ->assertJsonPath('attempts.attempts_allowed', 3)
            ->assertJsonPath('attempts.attempts_remaining', 1);
        $this->getJson("$grants?student_id={$student->id}")->assertOk()->assertJsonPath('count', 1)->assertJsonPath('data.0.reason', 'Completed remedial review with SME');
        $this->app['auth']->forgetGuards();

        $id = $this->postJson("/api/courses/$slug/certification/attempts", [], $headers)->assertCreated()->json('data.id');
        $answers = CertificationAttemptItem::where('certification_attempt_id', $id)->get()
            ->mapWithKeys(fn ($i) => [(string) $i->training_question_id => array_search($i->question->correct_answer, $i->options_mapping, true)])->all();
        $this->postJson("/api/certification/attempts/$id/answers", ['answers' => $answers], $headers)->assertOk();
        $result = $this->postJson("/api/certification/attempts/$id/complete", [], $headers)->assertOk()->assertJsonPath('data.passed', true);
        foreach (['option_explanations', 'difficulty', 'references', 'competency_tag', 'explanation'] as $field) {
            $this->assertArrayHasKey($field, $result->json('data.questions.0'));
        }

        // Unlimited when the admin clears the limit
        Sanctum::actingAs(User::factory()->create(), ['*'], 'sanctum');
        $this->putJson("/api/admin/trainings/{$this->training->id}/blueprint", ['max_attempts' => null])->assertOk()->assertJsonPath('data.max_attempts', null);
    }

    public function test_admin_module_quiz_settings(): void
    {
        $id = $this->training->id;
        $this->getJson("/api/admin/trainings/$id/module-quiz-settings")->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(), ['*'], 'sanctum');
        $this->getJson("/api/admin/trainings/$id/module-quiz-settings")
            ->assertOk()
            ->assertJsonPath('data.questions_per_attempt', null)
            ->assertJsonPath('data.pass_mark', 70)
            ->assertJsonCount(12, 'data.bank_sizes')
            ->assertJsonPath('data.bank_sizes.0.published_questions', 6);

        $this->putJson("/api/admin/trainings/$id/module-quiz-settings", ['questions_per_attempt' => 10, 'pass_mark' => 80])
            ->assertOk()
            ->assertJsonPath('data.questions_per_attempt', 10)
            ->assertJsonPath('data.pass_mark', 80);
        $this->putJson("/api/admin/trainings/$id/module-quiz-settings", ['pass_mark' => 0])->assertStatus(422);
        $this->putJson("/api/admin/trainings/$id/module-quiz-settings", ['questions_per_attempt' => null])->assertOk()->assertJsonPath('data.questions_per_attempt', null);
    }

    public function test_mcq_import_reads_quality_columns(): void
    {
        $dir = storage_path('framework/testing/quality-import-' . uniqid());
        File::makeDirectory($dir, 0755, true);
        $q = $this->module(1)->questions()->orderBy('id')->first();
        $path = "$dir/mcqs.csv";
        $header = ['module_number', 'question_number', 'question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'correct_answer', 'explanation', 'competency', 'difficulty', 'explanation_a', 'explanation_b', 'explanation_c', 'explanation_d', 'references'];
        $write = function (array $rows) use ($path, $header) {
            $h = fopen($path, 'w');
            fputcsv($h, $header);
            foreach ($rows as $r) {
                fputcsv($h, $r);
            }
            fclose($h);
        };

        try {
            $existing = [1, 1, $q->question, ...$q->options, $q->correct_answer, $q->explanation, $q->competency_tag, 'Hard', 'A is...', 'B is...', 'C is...', 'D is...', 'AIXX L1 curriculum | Module 1 | https://example.com/l1; IATA AHM | 514'];
            $new = [1, 7, 'A brand new draft question?', 'One', 'Two', 'Three', 'Four', 'B', 'Two is right', 'Role Awareness', 'easy', '', 'Because two', '', '', 'AIXX L1 curriculum'];

            $write([$existing, array_replace($new, [10 => 'extreme'])]);
            $this->artisan('curriculum:import-mcqs', ['file' => $path])->assertFailed();

            $write([$existing, $new]);
            $this->artisan('curriculum:import-mcqs', ['file' => $path, '--status' => 'draft'])->assertSuccessful();

            $q->refresh();
            $this->assertSame('hard', $q->difficulty);
            $this->assertSame(['A' => 'A is...', 'B' => 'B is...', 'C' => 'C is...', 'D' => 'D is...'], $q->option_explanations);
            $this->assertSame([
                ['title' => 'AIXX L1 curriculum', 'section' => 'Module 1', 'url' => 'https://example.com/l1'],
                ['title' => 'IATA AHM', 'section' => '514'],
            ], $q->question_references);
            $this->assertSame('published', $q->status); // existing questions keep their status

            $created = TrainingQuestion::where('question', 'A brand new draft question?')->firstOrFail();
            $this->assertSame('draft', $created->status);
            $this->assertSame('import', $created->source);
            $this->assertSame(['B' => 'Because two'], $created->option_explanations);

            $this->artisan('curriculum:import-mcqs', ['file' => $path, '--status' => 'live'])->assertFailed();
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
