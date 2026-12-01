<?php

namespace Tests\Feature;

use App\Models\CertificationAttemptItem;
use App\Models\ContentDraft;
use App\Models\KnowledgeCheck;
use App\Models\ModuleContent;
use App\Models\Student;
use App\Models\Training;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use App\Models\User;
use Database\Seeders\AircraftLoadControlSeeder;
use Database\Seeders\CurriculumGovernanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Certification bank + competency blueprint, question versions, AI content drafts and the safe module editor. */
class CurriculumEngineTest extends TestCase
{
    use RefreshDatabase;

    protected const SLUG = 'aircraft-load-control-level-1';

    protected Training $training;
    protected TrainingModule $module;
    protected array $users = [];
    protected array $geminiReply = [[], 200];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AircraftLoadControlSeeder::class);
        $this->seed(CurriculumGovernanceSeeder::class);
        config(['ai.providers.gemini.api_key' => 'test-gemini-key']);
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => fn () => Http::response(...$this->geminiReply)]);

        $this->training = Training::where('slug', self::SLUG)->firstOrFail();
        $this->module = $this->training->modules()->where('module_index', 1)->firstOrFail();
        foreach (['developer' => 'Curriculum Developer', 'sme1' => 'SME Reviewer', 'sme2' => 'SME Reviewer', 'ecs' => 'EduTech Curriculum Specialist', 'release' => 'Content Release Admin', 'admin' => null] as $key => $role) {
            $user = User::factory()->create(['name' => ucfirst($key)]);
            $role && $user->assignRole($role);
            $this->users[$key] = $user;
        }
    }

    protected function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->users[$who], ['*'], 'sanctum');
    }

    protected function student(): array
    {
        $this->app['auth']->forgetGuards();
        $s = Student::create([
            'uuid' => (string) Str::uuid(), 'registration_id' => 'AIXX-' . random_int(1000, 99999), 'full_name' => 'Learner',
            'email' => Str::random(8) . '@example.com', 'password' => bcrypt('secret123'),
        ]);

        return [$s, ['Authorization' => 'Bearer ' . $s->createToken('mobile')->plainTextToken, 'Accept' => 'application/json']];
    }

    protected function gemini(array $data): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 500, 'candidatesTokenCount' => 700],
        ];
    }

    /** Take an item (question or content draft) through SME1, SME2 and ECS. */
    protected function approveThroughEcs(string $base): void
    {
        foreach (['sme1', 'sme2', 'ecs'] as $who) {
            $this->as($who);
            $this->postJson("$base/review", ['decision' => 'approve'])->assertOk();
        }
    }

    public function test_certification_bank_with_competency_blueprint(): void
    {
        $tags = ['Load documentation' => 'Role Awareness', 'Weight and balance concepts' => 'Mass & Balance Concepts'];
        foreach ($this->training->modules()->orderBy('module_index')->take(2)->get() as $m) {
            foreach (range(1, 6) as $n) {
                $tag = array_keys($tags)[$n % 2];
                TrainingQuestion::create([
                    'training_module_id' => $m->id, 'bank' => 'certification', 'status' => 'published', 'source' => 'manual',
                    'question' => "Certification question {$m->module_index}-{$n} about {$tag}?", 'options' => ['One', 'Two', 'Three', 'Four'],
                    'correct_answer' => 'B', 'explanation' => 'Two is right.', 'competency_tag' => $tag,
                ]);
            }
        }

        // Certification-bank questions never reach module quizzes
        $this->getJson('/api/courses/' . self::SLUG . '/modules/1')->assertJsonPath('total_questions', 6);

        $this->as('admin');
        $url = "/api/admin/trainings/{$this->training->id}/blueprint";
        $this->putJson($url, ['group_by' => 'competency', 'topics' => [['module_index' => 1, 'topic' => 'x', 'min' => 1, 'max' => 2]]])->assertStatus(422);
        $topics = collect($tags)->map(fn ($area, $tag) => ['competency_tag' => $tag, 'competency_area' => $area, 'topic' => $tag, 'min' => 4, 'max' => 6])->values()->all();
        $this->putJson($url, ['question_source' => 'certification_bank', 'group_by' => 'competency', 'total_questions' => 10, 'topics' => $topics])
            ->assertOk()
            ->assertJsonPath('data.question_source', 'certification_bank')
            ->assertJsonPath('data.group_by', 'competency')
            ->assertJsonPath('data.bank_size', 12)
            ->assertJsonPath('data.topics.0.pool_size', 6)
            ->assertJsonPath('data.max_possible_questions', 12);

        $this->getJson('/api/courses/' . self::SLUG . '/assessment/blueprint')
            ->assertJsonPath('data.total_questions', 10)
            ->assertJsonPath('data.group_by', 'competency')
            ->assertJsonPath('data.topics.0.competency_tag', 'Load documentation')
            ->assertJsonPath('data.topics.0.module_index', null);

        [$student, $headers] = $this->student();
        $this->postJson('/api/courses/' . self::SLUG . '/acknowledge', ['accepted' => true], $headers)->assertOk();
        foreach ($this->training->modules()->get() as $m) {
            $answers = $m->questions()->moduleQuiz()->get()->mapWithKeys(fn ($q) => [(string) $q->id => $q->correct_answer])->all();
            $this->postJson('/api/courses/' . self::SLUG . "/modules/{$m->module_index}/submit-quiz", ['answers' => $answers], $headers)->assertJsonPath('passed', true);
        }

        $start = $this->postJson('/api/courses/' . self::SLUG . '/certification/attempts', [], $headers)->assertCreated()->assertJsonCount(10, 'data.questions');
        $id = $start->json('data.id');
        $items = CertificationAttemptItem::where('certification_attempt_id', $id)->with('question')->get();
        $this->assertTrue($items->every(fn ($i) => $i->question->bank === 'certification'));
        $perTag = $items->countBy(fn ($i) => $i->question->competency_tag);
        $this->assertGreaterThanOrEqual(4, $perTag['Load documentation']);
        $this->assertGreaterThanOrEqual(4, $perTag['Weight and balance concepts']);

        $answers = $items->mapWithKeys(fn ($i) => [(string) $i->training_question_id => array_search('B', $i->options_mapping, true)])->all();
        $this->postJson("/api/certification/attempts/$id/answers", ['answers' => $answers], $headers)->assertOk();
        $result = $this->postJson("/api/certification/attempts/$id/complete", [], $headers)->assertOk()->assertJsonPath('data.passed', true);
        $this->assertEqualsCanonicalizing(array_keys($tags), array_column($result->json('data.topic_results'), 'competency_tag'));

        // Certification topic results feed the competency profile through competency_area
        $profile = collect($this->getJson('/api/me/competency-profile?course=' . self::SLUG, $headers)->assertOk()->json('data.0.areas'));
        $moduleEvidence = ModuleContent::where('competency_area', 'Mass & Balance Concepts')->where('lang', 'en')->count();
        $this->assertSame($moduleEvidence + 1, $profile->firstWhere('area', 'Mass & Balance Concepts')['evidence_count']);
    }

    public function test_published_question_changes_go_through_a_reviewed_new_version(): void
    {
        $q = $this->module->questions()->orderBy('id')->first();

        // A learner answers it in a module quiz attempt
        [, $headers] = $this->student();
        $attemptId = $this->postJson('/api/courses/' . self::SLUG . '/modules/1/quiz/attempts', [], $headers)->assertCreated()->json('data.id');
        $this->postJson("/api/module-quiz/attempts/$attemptId/submit", ['answers' => []], $headers)->assertOk();
        $original = $q->question;

        $this->as('sme1');
        $this->putJson("/api/admin/training-questions/{$q->id}", ['explanation' => 'x'])->assertStatus(409)->assertJsonPath('code', 'question_locked');
        $this->getJson("/api/admin/training-questions/{$q->id}")->assertJsonPath('data.allowed_actions', ['new_version']);
        $v2 = $this->postJson("/api/admin/training-questions/{$q->id}/new-version", [
            'question' => 'What is the main purpose of aircraft load control in safe operations?',
            'comment' => 'Clearer wording',
        ])->assertCreated()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.supersedes_id', $q->id)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.review_trail.0.action', 'new_version')
            ->json('data.id');
        $this->postJson("/api/admin/training-questions/{$q->id}/new-version", [])->assertStatus(409)->assertJsonPath('code', 'version_in_progress');
        $this->getJson("/api/admin/training-questions/{$q->id}")->assertJsonPath('data.open_version_id', $v2);

        // Old version stays live while v2 is in review
        $this->getJson('/api/courses/' . self::SLUG . '/modules/1')->assertJsonPath('total_questions', 6);

        $this->approveThroughEcs("/api/admin/training-questions/$v2");
        $this->as('release');
        $this->postJson("/api/admin/training-questions/$v2/publish")->assertOk()->assertJsonPath('data.status', 'published');

        $this->assertSame('archived', $q->fresh()->status);
        $this->assertSame('superseded', $q->reviews()->latest('id')->first()->action);
        $module = $this->getJson('/api/courses/' . self::SLUG . '/modules/1')->assertJsonPath('total_questions', 6)->json('questions');
        $this->assertContains($v2, array_column($module, 'id'));
        $this->assertNotContains($q->id, array_column($module, 'id'));

        // The learner's earlier attempt still shows the wording they saw
        $this->app['auth']->forgetGuards();
        $old = collect($this->getJson("/api/module-quiz/attempts/$attemptId", $headers)->json('data.questions'))->firstWhere('question_id', $q->id);
        $this->assertSame($original, $old['question']);
    }

    public function test_ai_lesson_and_knowledge_check_drafts_are_reviewed_then_released(): void
    {
        $lesson = [
            'competency_area' => 'Role Awareness',
            'operational_boundary' => 'No live load control.',
            'objectives' => ['Explain A.', 'Describe B.', 'Identify C.'],
            'terminology' => ['Load control', 'Turnaround'],
            'cards' => [
                ['heading' => 'Why it matters', 'body' => 'Body one.', 'type' => 'text'],
                ['heading' => 'Who is involved', 'body' => 'Body two.', 'type' => 'text'],
                ['heading' => 'Operational boundary', 'body' => 'Education only.', 'type' => 'warning'],
            ],
            'scenarios' => [['title' => 'Scenario 1', 'description' => 'A process map.']],
            'summary' => ['Point one.', 'Point two.'],
        ];
        $image = 'https://example.com/scenario-1.png';
        $content = ModuleContent::where('training_module_id', $this->module->id)->where('lang', 'en')->first();
        $content->update(['scenarios' => array_replace_recursive($content->scenarios, [0 => ['image_url' => $image]])]);

        $this->as('developer');
        $base = "/api/admin/training-modules/{$this->module->id}/ai-generate-content";

        // Output without a boundary warning card is rejected
        $bad = $lesson;
        $bad['cards'][2]['type'] = 'text';
        $this->geminiReply = [$this->gemini($bad), 200];
        $this->postJson($base, ['kind' => 'lesson'])->assertStatus(202)->assertJsonPath('data.run.status', 'failed')->assertJsonPath('data.draft', null);

        $this->geminiReply = [$this->gemini($lesson), 200];
        $draftId = $this->postJson($base, ['kind' => 'lesson', 'source_text' => 'Extra curriculum text', 'instructions' => 'Keep it short'])
            ->assertStatus(202)
            ->assertJsonPath('data.run.status', 'completed')
            ->assertJsonPath('data.draft.status', 'draft')
            ->assertJsonPath('data.draft.review_stage', 'sme1')
            ->json('data.draft.id');
        Http::assertSent(fn ($r) => str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Extra curriculum text'));

        $this->as('sme1');
        $this->getJson("/api/admin/content-drafts/$draftId")->assertOk()
            ->assertJsonPath('data.payload.cards.0.heading', 'Why it matters')
            ->assertJsonPath('data.current_live.cards.0.heading', 'Why load control exists');
        $edited = $lesson;
        $edited['summary'] = ['Point one.'];
        $this->putJson("/api/admin/content-drafts/$draftId", ['payload' => $edited])->assertStatus(422)->assertJsonPath('code', 'invalid_payload');
        $edited['summary'] = ['Point one, edited.', 'Point two.'];
        $this->putJson("/api/admin/content-drafts/$draftId", ['payload' => $edited, 'comment' => 'Tightened summary'])->assertOk()
            ->assertJsonPath('data.payload.summary.0', 'Point one, edited.')
            ->assertJsonPath('data.review_trail.1.action', 'edit');

        // Learners still see the old lesson until release
        $this->getJson('/api/courses/' . self::SLUG . '/modules/1/lesson')->assertJsonPath('data.cards.0.heading', 'Why load control exists');

        $this->approveThroughEcs("/api/admin/content-drafts/$draftId");
        $this->as('release');
        $this->postJson("/api/admin/content-drafts/$draftId/publish")->assertOk()->assertJsonPath('data.status', 'published');

        $this->getJson('/api/courses/' . self::SLUG . '/modules/1/lesson')->assertOk()
            ->assertJsonPath('data.cards.0.heading', 'Why it matters')
            ->assertJsonPath('data.scenarios.0.image_url', $image);
        $this->as('sme1');
        $this->putJson("/api/admin/content-drafts/$draftId", ['payload' => $edited])->assertStatus(409);

        // Knowledge checks, with a reviewer-requested regeneration
        $checks = ['knowledge_checks' => [
            ['question' => 'Why does load control need many teams?', 'suggested_answer' => 'Because each team supplies part of the load picture.'],
            ['question' => 'What happens if load figures are late?', 'suggested_answer' => 'The departure may be delayed while figures are confirmed.'],
        ]];
        $this->as('developer');
        $this->geminiReply = [$this->gemini($checks), 200];
        $checksId = $this->postJson($base, ['kind' => 'knowledge_checks', 'count' => 2])->assertStatus(202)->json('data.draft.id');

        $this->as('sme1');
        $checks['knowledge_checks'][1]['question'] = 'What can late load figures cause at departure?';
        $this->geminiReply = [$this->gemini($checks), 200];
        $this->postJson("/api/admin/content-drafts/$checksId/review", ['decision' => 'request_regeneration', 'comment' => 'Rephrase the second check'])
            ->assertStatus(202)
            ->assertJsonPath('data.regeneration_run.status', 'completed')
            ->assertJsonPath('data.draft.payload.knowledge_checks.1.question', 'What can late load figures cause at departure?');

        $this->approveThroughEcs("/api/admin/content-drafts/$checksId");
        $this->as('release');
        $this->postJson("/api/admin/content-drafts/$checksId/publish")->assertOk();
        $this->assertSame(2, KnowledgeCheck::where('training_module_id', $this->module->id)->where('lang', 'en')->count());

        // Modules without any material need source text
        $empty = TrainingModule::create(['training_id' => $this->training->id, 'module_index' => 13, 'title' => 'New module', 'is_published' => false]);
        $this->as('developer');
        $this->postJson("/api/admin/training-modules/{$empty->id}/ai-generate-content", ['kind' => 'lesson'])->assertStatus(422)->assertJsonPath('code', 'source_required');
        $this->assertSame(2, ContentDraft::count()); // the failed run created no draft
    }

    public function test_module_editor_keeps_history_and_governed_questions(): void
    {
        $questions = $this->module->questions()->orderBy('id')->get();
        [$answered, $edited, $removed] = [$questions[0], $questions[1], $questions[2]];

        // Learners answered the first question in a certification-like history (module quiz attempt)
        [, $headers] = $this->student();
        $attemptId = $this->postJson('/api/courses/' . self::SLUG . '/modules/1/quiz/attempts', [], $headers)->json('data.id');
        \App\Models\ModuleQuizAttemptItem::where('module_quiz_attempt_id', $attemptId)->where('training_question_id', '!=', $answered->id)->delete();

        $ai = TrainingQuestion::create([
            'training_module_id' => $this->module->id, 'question' => 'An AI draft in review?', 'options' => ['A1', 'B1', 'C1', 'D1'],
            'correct_answer' => 'A', 'status' => 'draft', 'review_stage' => 'sme1', 'source' => 'ai',
        ]);

        $this->as('admin');
        $listed = $this->getJson("/api/admin/training-modules?training_id={$this->training->id}")->json('0.questions');
        $this->assertNotContains($ai->id, array_column($listed, 'id'));

        $payload = collect($listed)->reject(fn ($q) => $q['id'] === $removed->id)->map(function ($q) use ($answered, $edited) {
            $opts = $q['options'];
            $q['options'] = ['A' => $opts[0], 'B' => $opts[1], 'C' => $opts[2], 'D' => $opts[3]];
            if ($q['id'] === $answered->id || $q['id'] === $edited->id) {
                $q['question'] .= ' (edited)';
            }
            return $q;
        })->values()->all();
        $payload[] = ['question' => 'A brand new manual question?', 'options' => ['A' => 'w', 'B' => 'x', 'C' => 'y', 'D' => 'z'], 'correct_answer' => 'C', 'explanation' => ''];

        $res = $this->putJson("/api/admin/training-modules/{$this->module->id}", [
            'module_index' => 1, 'title' => $this->module->title, 'is_published' => true, 'questions' => $payload,
        ])->assertOk()
            ->assertJsonPath('question_sync.created', 1)
            ->assertJsonPath('question_sync.updated', 1)
            ->assertJsonPath('question_sync.versioned', 1)
            ->assertJsonPath('question_sync.deleted', 1);

        $this->assertSame('archived', $answered->fresh()->status);
        $this->assertSame(2, TrainingQuestion::where('supersedes_id', $answered->id)->value('version'));
        $this->assertStringEndsWith('(edited)', $edited->fresh()->question);
        $this->assertNull(TrainingQuestion::find($removed->id));
        $this->assertSame('draft', $ai->fresh()->status); // governed question untouched
        $this->assertSame(['w', 'x', 'y', 'z'], TrainingQuestion::where('question', 'A brand new manual question?')->first()->options);
        $this->assertCount(6, $res->json('questions'));
    }
}
