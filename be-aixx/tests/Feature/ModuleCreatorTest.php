<?php

namespace Tests\Feature;

use App\Models\AiGenerationRun;
use App\Models\AiProvider;
use App\Models\Training;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use App\Models\User;
use App\Services\ModuleCreator\QuestionGenerator;
use Database\Seeders\AircraftLoadControlSeeder;
use Database\Seeders\CurriculumGovernanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Module Creator: Gemini generation (faked), provider control, and the SME/SME/ECS/release workflow. */
class ModuleCreatorTest extends TestCase
{
    use RefreshDatabase;

    protected const SLUG = 'aircraft-load-control-level-1';

    protected Training $training;
    protected TrainingModule $module;
    protected array $users = [];

    /** What the faked Gemini API answers next: [body, status]. */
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

        foreach ([
            'developer' => 'Curriculum Developer',
            'sme1' => 'SME Reviewer',
            'sme2' => 'SME Reviewer',
            'ecs' => 'EduTech Curriculum Specialist',
            'release' => 'Content Release Admin',
            'aiadmin' => 'AI Administrator',
            'nobody' => null,
        ] as $key => $role) {
            $user = User::factory()->create(['name' => ucfirst($key)]);
            if ($role) {
                $user->assignRole($role);
            }
            $this->users[$key] = $user;
        }
    }

    protected function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->users[$who], ['*'], 'sanctum');
    }

    /** A question that passes validation for the module, citing real curriculum sections. */
    protected function aiQuestion(string $text, string $difficulty = 'medium', array $overrides = []): array
    {
        $context = app(QuestionGenerator::class)->context($this->module);

        return array_replace([
            'question' => $text,
            'options' => ['A' => 'Coordinate reliable load information', 'B' => 'Sell baggage allowance', 'C' => 'Plan crew rosters', 'D' => 'Clean the aircraft cabin'],
            'correct_answer' => 'A',
            'explanation' => 'Load control coordinates reliable load information.',
            'option_explanations' => ['A' => 'Correct.', 'B' => 'Commercial task.', 'C' => 'Crew planning task.', 'D' => 'Cabin service task.'],
            'competency_tag' => 'Role awareness / safety purpose',
            'difficulty' => $difficulty,
            'references' => [['title' => $context['reference_title'], 'section' => $context['sections'][0]]],
        ], $overrides);
    }

    protected function gemini(array $questions, int $in = 1000, int $out = 2000): array
    {
        return [
            'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode(['questions' => $questions])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out, 'totalTokenCount' => $in + $out],
            'modelVersion' => 'gemini-2.5-flash',
        ];
    }

    protected function generate(int $count, array $questions): \Illuminate\Testing\TestResponse
    {
        $this->geminiReply = [$this->gemini($questions), 200];
        $this->as('developer');

        return $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => $count]);
    }

    public function test_generation_validates_output_saves_drafts_and_records_cost(): void
    {
        $this->as('nobody');
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 3])
            ->assertForbidden()->assertJsonPath('code', 'forbidden')->assertJsonPath('required_permission', 'ai-generate');
        $this->getJson('/api/admin/module-creator/capabilities')->assertOk()->assertJsonPath('data.permissions', []);

        $existing = $this->module->questions()->first()->question;
        $context = app(QuestionGenerator::class)->context($this->module);
        $response = $this->generate(3, [
            $this->aiQuestion('Which team builds the final load picture before departure?', 'easy'),
            $this->aiQuestion('Why must load information be reconciled before departure?'),
            $this->aiQuestion('What is the main purpose of a load control interface map?', 'hard'),
            $this->aiQuestion('Which reference supports this made-up fact?', 'medium', ['references' => [['title' => 'IATA AHM', 'section' => 'AHM 514']]]),
            $this->aiQuestion($existing),
        ])->assertStatus(202)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.kind', 'module_mcqs')
            ->assertJsonPath('data.provider', 'gemini')
            ->assertJsonPath('data.created_count', 3)
            ->assertJsonPath('data.rejected_count', 2)
            ->assertJsonPath('data.input_tokens', 1000)
            ->assertJsonPath('data.output_tokens', 2000)
            ->assertJsonPath('data.requested_by.id', $this->users['developer']->id);
        $this->assertEqualsWithDelta(0.0053, $response->json('data.cost_usd'), 0.000001);

        // Key in a header (never the URL), JSON mode with a schema, prompt built from the module's own curriculum
        Http::assertSent(function (HttpRequest $request) use ($context) {
            $body = $request->data();
            return $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && str_contains($request->url(), '/models/gemini-2.5-flash:generateContent')
                && !str_contains($request->url(), 'test-gemini-key')
                && $body['generationConfig']['responseMimeType'] === 'application/json'
                && $body['generationConfig']['responseSchema']['type'] === 'OBJECT'
                && str_contains($body['contents'][0]['parts'][0]['text'], 'Why load control exists')
                && str_contains($body['contents'][0]['parts'][0]['text'], $context['reference_title'])
                && str_contains($body['contents'][0]['parts'][0]['text'], '1 easy, 1 medium, 1 hard');
        });

        $drafts = TrainingQuestion::where('source', 'ai')->get();
        $this->assertCount(3, $drafts);
        $this->assertTrue($drafts->every(fn ($q) => $q->status === 'draft' && $q->review_stage === 'sme1'));
        $this->assertSame(['A' => 'Correct.', 'B' => 'Commercial task.', 'C' => 'Crew planning task.', 'D' => 'Cabin service task.'], $drafts[0]->option_explanations);
        $this->assertSame($context['sections'][0], $drafts[0]->question_references[0]['section']);

        // Drafts never reach learners
        $this->getJson('/api/courses/' . self::SLUG . '/modules/1')->assertJsonPath('total_questions', 6);

        $runId = $response->json('data.id');
        $run = $this->getJson("/api/admin/ai/generation-runs/$runId")->assertOk()->assertJsonCount(3, 'data.questions')->json('data');
        $this->assertStringContainsString('not a section of the supplied curriculum', $run['rejected_items'][0]['reasons'][0]);
        $this->assertSame('Duplicates an existing question.', $run['rejected_items'][1]['reasons'][0]);
        $this->getJson('/api/admin/ai/generation-runs?module_id=' . $this->module->id)->assertOk()->assertJsonPath('data.total', 1);

        // Reviewers see them in their queue
        $this->as('sme1');
        $this->getJson('/api/admin/question-review?mine=1&source=ai')->assertOk()->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.data.0.review_stage', 'sme1')
            ->assertJsonPath('data.data.0.allowed_actions', ['approve', 'reject', 'edit', 'request_regeneration']);
        $this->getJson('/api/admin/module-creator/capabilities')->assertJsonPath('data.permissions', ['curriculum-review-sme']);

        // Input validation
        $this->as('developer');
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 21])->assertStatus(422);
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 3, 'difficulty' => ['easy' => 1, 'medium' => 1, 'hard' => 0]])->assertStatus(422);
    }

    public function test_provider_failures_credentials_budget_and_usage_are_controlled(): void
    {
        // A provider error fails the run but keeps the audit record
        $this->geminiReply = [['error' => ['message' => 'API key not valid.']], 400];
        $this->as('developer');
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 2])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error', 'Gemini request failed: API key not valid.');
        $this->assertSame(0, TrainingQuestion::where('source', 'ai')->count());

        // Only the AI administrator manages providers
        $this->getJson('/api/admin/ai/providers')->assertForbidden();
        $this->as('aiadmin');
        $this->getJson('/api/admin/ai/providers')->assertOk()
            ->assertJsonPath('data.0.name', 'gemini')
            ->assertJsonPath('data.0.integrated', true)
            ->assertJsonPath('data.0.api_key_source', 'env')
            ->assertJsonPath('data.0.api_key_hint', '••••-key');

        $response = $this->putJson('/api/admin/ai/providers/gemini', ['api_key' => 'AIza-new-secret-9876', 'model' => 'gemini-2.5-pro', 'monthly_budget_usd' => 0.005])
            ->assertOk()
            ->assertJsonPath('data.model', 'gemini-2.5-pro')
            ->assertJsonPath('data.api_key_source', 'admin')
            ->assertJsonPath('data.api_key_hint', '••••9876');
        $this->assertStringNotContainsString('new-secret', $response->getContent());
        $stored = DB::table('ai_providers')->where('name', 'gemini')->value('api_key');
        $this->assertStringNotContainsString('new-secret', $stored); // encrypted at rest
        $log = DB::table('activity_log')->where('description', 'ai_provider_updated')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('new-secret', $log->properties);
        $this->putJson('/api/admin/ai/providers/openai', ['is_enabled' => true])->assertNotFound();
        $this->putJson('/api/admin/ai/providers/gemini', ['model' => 'bad model; drop'])->assertStatus(422);

        // The stored key is now used
        $this->geminiReply = [$this->gemini([$this->aiQuestion('Which team owns the passenger figures in the load picture?')]), 200];
        $this->as('developer');
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 1])->assertStatus(202)->assertJsonPath('data.status', 'completed');
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('x-goog-api-key', 'AIza-new-secret-9876') && str_contains($r->url(), 'gemini-2.5-pro'));

        // That run cost $0.0053, over the $0.005 monthly budget
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 1])
            ->assertStatus(422)->assertJsonPath('code', 'ai_budget_exceeded');

        $this->as('aiadmin');
        $this->putJson('/api/admin/ai/providers/gemini', ['monthly_budget_usd' => null, 'is_enabled' => false])->assertOk();
        $this->as('developer');
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 1])
            ->assertStatus(422)->assertJsonPath('code', 'ai_provider_disabled');

        $this->as('aiadmin');
        $this->putJson('/api/admin/ai/providers/gemini', ['is_enabled' => true, 'api_key' => null])->assertOk();
        config(['ai.providers.gemini.api_key' => null]);
        $this->as('developer');
        $this->postJson("/api/admin/training-modules/{$this->module->id}/ai-generate", ['count' => 1])
            ->assertStatus(422)->assertJsonPath('code', 'ai_key_missing');

        $this->as('aiadmin');
        $usage = $this->getJson('/api/admin/ai/usage')->assertOk()
            ->assertJsonPath('data.totals.runs', 2)
            ->assertJsonPath('data.totals.failed', 1)
            ->assertJsonPath('data.totals.questions_created', 1)
            ->json('data');
        $this->assertEqualsWithDelta(0.0053, $usage['totals']['cost_usd'], 0.00001);
        $this->assertSame($this->users['developer']->id, $usage['by_requester'][0]['user_id']);
    }

    public function test_two_independent_smes_then_ecs_then_release(): void
    {
        $this->generate(1, [$this->aiQuestion('Which team builds the final load picture before departure?')])->assertStatus(202);
        $q = TrainingQuestion::where('source', 'ai')->firstOrFail();
        $review = "/api/admin/training-questions/{$q->id}/review";

        $this->as('ecs');
        $this->postJson($review, ['decision' => 'approve'])->assertForbidden()->assertJsonPath('required_permission', 'curriculum-review-sme');

        $this->as('sme1');
        $this->postJson($review, ['decision' => 'approve', 'comment' => 'Accurate'])->assertOk()
            ->assertJsonPath('data.status', 'in_review')->assertJsonPath('data.review_stage', 'sme2');
        $this->postJson($review, ['decision' => 'approve'])->assertStatus(409)->assertJsonPath('code', 'independent_review_required');

        $this->as('sme2');
        $this->postJson($review, ['decision' => 'approve'])->assertOk()->assertJsonPath('data.review_stage', 'ecs');
        $this->postJson($review, ['decision' => 'approve'])->assertForbidden(); // ECS stage needs the ECS permission

        $this->as('ecs');
        $this->postJson($review, ['decision' => 'approve', 'comment' => 'Meets educational quality'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.review_stage', 'release')
            ->assertJsonPath('data.allowed_actions', ['edit', 'request_regeneration']);

        $this->as('sme1');
        $this->postJson("/api/admin/training-questions/{$q->id}/publish")->assertForbidden();

        $this->as('release');
        $this->postJson($review, ['decision' => 'approve'])->assertStatus(409)->assertJsonPath('code', 'use_publish');
        $this->postJson("/api/admin/training-modules/{$this->module->id}/publish-approved")->assertOk()
            ->assertJsonPath('data.published_count', 1)->assertJsonPath('data.published_bank_size', 7);

        $this->getJson('/api/courses/' . self::SLUG . '/modules/1')->assertJsonPath('total_questions', 7);
        $this->getJson('/api/courses/' . self::SLUG . '/assessment/blueprint')->assertJsonPath('data.topics.0.pool_size', 7);

        $trail = $this->getJson("/api/admin/training-questions/{$q->id}")->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.allowed_actions', ['archive'])
            ->json('data.review_trail');
        $this->assertSame(['generated', 'approve', 'approve', 'approve', 'publish'], array_column($trail, 'action'));
        $this->assertSame(['Sme1', 'Sme2', 'Ecs', 'Release'], array_column(array_column(array_slice($trail, 1), 'reviewer'), 'name'));

        // Published questions are locked; archiving withdraws them
        $this->as('sme1');
        $this->putJson("/api/admin/training-questions/{$q->id}", ['explanation' => 'Changed'])->assertStatus(409)->assertJsonPath('code', 'question_locked');
        $this->as('release');
        $this->postJson("/api/admin/training-questions/{$q->id}/archive")->assertStatus(422);
        $this->postJson("/api/admin/training-questions/{$q->id}/archive", ['comment' => 'Superseded'])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->getJson('/api/courses/' . self::SLUG . '/modules/1')->assertJsonPath('total_questions', 6);
    }

    public function test_edit_restarts_review_reject_regenerate_and_bulk(): void
    {
        $this->generate(2, [
            $this->aiQuestion('Which team builds the final load picture before departure?'),
            $this->aiQuestion('Why must load information be reconciled before departure?'),
        ])->assertStatus(202);
        [$q1, $q2] = TrainingQuestion::where('source', 'ai')->orderBy('id')->get()->all();

        // SME1 approves, SME2 edits: review restarts at SME level 1
        $this->as('sme1');
        $this->postJson("/api/admin/training-questions/{$q1->id}/review", ['decision' => 'approve'])->assertOk();
        $this->as('sme2');
        $this->putJson("/api/admin/training-questions/{$q1->id}", [
            'explanation' => 'Load control brings the load picture together.',
            'difficulty' => 'easy',
            'references' => [['title' => 'AIXX Level 1 curriculum', 'section' => 'Module 1']],
            'comment' => 'Clearer explanation',
        ])->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.review_stage', 'sme1')
            ->assertJsonPath('data.difficulty', 'easy')
            ->assertJsonPath('data.review_trail.2.action', 'edit')
            ->assertJsonPath('data.review_trail.2.changes.explanation.to', 'Load control brings the load picture together.');
        $this->putJson("/api/admin/training-questions/{$q1->id}", ['correct_answer' => 'F'])->assertStatus(422);

        // New cycle: the earlier approver can approve again, but still not twice in this cycle
        $this->postJson("/api/admin/training-questions/{$q1->id}/review", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.review_stage', 'sme2');
        $this->as('sme1');
        $this->postJson("/api/admin/training-questions/{$q1->id}/review", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.review_stage', 'ecs');

        // Reject needs a reason
        $this->postJson("/api/admin/training-questions/{$q2->id}/review", ['decision' => 'reject'])->assertStatus(422)->assertJsonPath('code', 'comment_required');
        $this->postJson("/api/admin/training-questions/{$q2->id}/review", ['decision' => 'reject', 'comment' => 'Distractors too obvious'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.review_stage', null);

        // Regeneration rewrites the rejected question in place and sends it back to SME level 1
        $this->geminiReply = [$this->gemini([
            $this->aiQuestion('Why does load control reconcile figures from several teams before departure?', 'hard'),
        ], 800, 400), 200];
        $this->postJson("/api/admin/training-questions/{$q2->id}/review", ['decision' => 'request_regeneration'])->assertStatus(422);
        $this->postJson("/api/admin/training-questions/{$q2->id}/review", ['decision' => 'request_regeneration', 'comment' => 'Make the distractors more plausible'])
            ->assertStatus(202)
            ->assertJsonPath('data.regeneration_run.status', 'completed')
            ->assertJsonPath('data.question.status', 'draft')
            ->assertJsonPath('data.question.review_stage', 'sme1')
            ->assertJsonPath('data.question.question', 'Why does load control reconcile figures from several teams before departure?');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Make the distractors more plausible'));
        $this->assertSame(AiGenerationRun::KIND_REGENERATION, AiGenerationRun::latest('id')->first()->kind);
        $actions = array_column($this->getJson("/api/admin/training-questions/{$q2->id}")->json('data.review_trail'), 'action');
        $this->assertSame(['generated', 'reject', 'request_regeneration', 'regenerated'], $actions);

        // Bulk tick-box approval: per-question results
        $this->as('sme2');
        $this->postJson('/api/admin/question-review/bulk', ['question_ids' => [$q2->id, $q1->id, 999999], 'decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.processed', 1)
            ->assertJsonPath('data.failed', 2)
            ->assertJsonPath('data.results.0.review_stage', 'sme2')
            ->assertJsonPath('data.results.1.code', 'forbidden') // q1 is at the ECS stage
            ->assertJsonPath('data.results.2.code', 'not_found');

        // Only reviewers, release admins and generators can open the queue
        $this->as('nobody');
        $this->getJson('/api/admin/question-review')->assertForbidden();
        $this->as('aiadmin');
        $this->getJson('/api/admin/question-review')->assertOk()->assertJsonPath('data.total', 2);
    }

    public function test_draft_import_enters_review_at_sme_level_one(): void
    {
        $dir = storage_path('framework/testing/draft-import-' . uniqid());
        mkdir($dir, 0755, true);
        $path = "$dir/mcqs.csv";
        $h = fopen($path, 'w');
        fputcsv($h, ['module_number', 'question_number', 'question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'correct_answer']);
        fputcsv($h, [1, 7, 'An imported draft question for review?', 'One', 'Two', 'Three', 'Four', 'B']);
        fclose($h);

        try {
            $this->artisan('curriculum:import-mcqs', ['file' => $path, '--status' => 'approved'])->assertFailed();
            $this->artisan('curriculum:import-mcqs', ['file' => $path, '--status' => 'draft'])->assertSuccessful();
        } finally {
            @unlink($path);
            @rmdir($dir);
        }

        $q = TrainingQuestion::where('question', 'An imported draft question for review?')->firstOrFail();
        $this->assertSame(['draft', 'sme1', 'import'], [$q->status, $q->review_stage, $q->source]);
        $this->as('sme1');
        $this->postJson("/api/admin/training-questions/{$q->id}/review", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.review_stage', 'sme2');
    }
}
