<?php

namespace App\Services\ModuleCreator;

use App\Models\AiGenerationRun;
use App\Models\ContentDraft;
use App\Models\ContentReview;
use App\Models\TrainingModule;
use App\Services\Ai\AiException;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiRequest;
use Illuminate\Support\Facades\DB;

/**
 * Drafts module lesson content (objectives, lesson cards, terminology, scenarios, summary)
 * or knowledge checks from the module's own material plus any source text the curriculum
 * team supplies. Output is validated and saved as a content draft for SME level 1 review;
 * nothing changes for learners until the draft is released.
 */
class ContentGenerator
{
    public const PROMPT_VERSION = 'content-v1';

    public const LESSON_LIMITS = ['objectives' => [3, 10], 'cards' => [3, 15], 'summary' => [2, 10], 'scenarios' => [0, 5]];

    public function __construct(protected AiManager $ai, protected QuestionGenerator $questions)
    {
    }

    public function execute(AiGenerationRun $run): void
    {
        $run->update(['status' => 'running', 'started_at' => now()]);
        $provider = $run->aiProvider;
        $module = $run->module()->with('training')->first();
        $draft = $run->content_draft_id ? ContentDraft::find($run->content_draft_id) : null;
        $options = $run->options ?? [];

        try {
            if (!$provider) {
                throw new AiException('The AI provider for this run no longer exists.');
            }
            if ($run->kind === AiGenerationRun::KIND_CONTENT_REGENERATION && !$draft) {
                throw new AiException('The content draft to regenerate no longer exists.');
            }

            $kind = $draft?->kind ?? ($run->kind === AiGenerationRun::KIND_KNOWLEDGE_CHECKS ? 'knowledge_checks' : 'lesson');
            $lang = $draft?->lang ?? ($options['lang'] ?? 'en');
            $request = $this->request($module, $kind, $lang, $options, $draft);
            $response = $this->ai->driver($provider)->generateJson($provider, $request);
            [$payload, $reasons] = $kind === 'knowledge_checks'
                ? $this->validateChecks($response->data, (int) ($options['count'] ?? count($draft?->payload['knowledge_checks'] ?? []) ?: 5))
                : $this->validateLesson($response->data);

            if ($payload !== null) {
                DB::transaction(fn () => $draft ? $this->replace($run, $draft, $payload) : $this->create($run, $module, $kind, $lang, $payload));
            }

            $run->update([
                'status' => $payload === null ? 'failed' : 'completed',
                'error' => $payload === null ? 'The provider output did not pass validation.' : null,
                'created_count' => $payload === null ? 0 : 1,
                'rejected_count' => $payload === null ? 1 : 0,
                'rejected_items' => $reasons ? [['index' => 1, 'question' => null, 'reasons' => $reasons]] : null,
                'input_tokens' => $response->inputTokens,
                'output_tokens' => $response->outputTokens,
                'cost_usd' => $provider->costFor($response->inputTokens, $response->outputTokens),
                'model' => $response->model,
                'completed_at' => now(),
            ]);
        } catch (AiException $e) {
            $run->update([
                'status' => 'failed',
                'error' => $e->getMessage(),
                'input_tokens' => $e->inputTokens,
                'output_tokens' => $e->outputTokens,
                'cost_usd' => $provider?->costFor($e->inputTokens, $e->outputTokens) ?? 0,
                'completed_at' => now(),
            ]);
        }
    }

    /** Whether the module has any material the AI can work from (or the admin supplied source text). */
    public function hasSource(TrainingModule $module, ?string $sourceText): bool
    {
        return trim((string) $sourceText) !== ''
            || $module->contents()->exists()
            || trim((string) $module->study_notes) !== '';
    }

    // ---- Prompt ------------------------------------------------------------

    protected function request(TrainingModule $module, string $kind, string $lang, array $options, ?ContentDraft $draft): AiRequest
    {
        $context = $this->questions->context($module);
        $system = implode("\n", [
            'You are an instructional designer writing self-paced digital lessons for AIXX Academy professional training courses.',
            'Use only the source material in the user message. Do not invent facts, figures, procedures, regulations,',
            'or aircraft-, airline- or operator-specific data, and stay within the course and module boundaries.',
            'Write clearly for adult learners, one idea per lesson card, in plain professional language.',
            'Return JSON only.',
        ]);

        $parts = ["=== EXISTING MODULE MATERIAL ===\n" . $context['material']];
        if (!empty($options['source_text'])) {
            $parts[] = "=== SOURCE TEXT FROM THE CURRICULUM TEAM ===\n" . $options['source_text'];
        }
        if ($draft) {
            $parts[] = "=== CURRENT DRAFT ===\n" . json_encode($draft->payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        }

        $language = $lang === 'en' ? 'English' : "the language with code '{$lang}' (keep standard technical terms recognisable)";
        if ($kind === 'knowledge_checks') {
            $count = (int) ($options['count'] ?? count($draft?->payload['knowledge_checks'] ?? []) ?: 5);
            $task = "Write {$count} open-ended knowledge-check questions in {$language} that make the learner explain a key idea of this module in their own words, each with a model (suggested) answer of 1-3 sentences.";
            $schema = [
                'type' => 'object',
                'properties' => ['knowledge_checks' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['question' => ['type' => 'string'], 'suggested_answer' => ['type' => 'string']],
                    'required' => ['question', 'suggested_answer'],
                ]]],
                'required' => ['knowledge_checks'],
            ];
        } else {
            $task = "Write the complete lesson package for this module in {$language}: 3-10 measurable learning objectives; key terminology;"
                . ' 3-15 lesson cards (heading + body, type "text"), including one card of type "warning" headed "Operational boundary" that restates the boundary;'
                . ' up to 5 short practice scenarios (title + description, describing a picture or situation the learner reflects on); 2-10 summary points;'
                . ' the competency area; and a one-sentence operational boundary.';
            $schema = [
                'type' => 'object',
                'properties' => [
                    'competency_area' => ['type' => 'string'],
                    'operational_boundary' => ['type' => 'string'],
                    'objectives' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'terminology' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'cards' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => ['heading' => ['type' => 'string'], 'body' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => ['text', 'warning']]],
                        'required' => ['heading', 'body', 'type'],
                    ]],
                    'scenarios' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => ['title' => ['type' => 'string'], 'description' => ['type' => 'string']],
                        'required' => ['title', 'description'],
                    ]],
                    'summary' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['competency_area', 'operational_boundary', 'objectives', 'terminology', 'cards', 'scenarios', 'summary'],
            ];
        }

        if ($draft) {
            $task = 'Revise the current draft. ' . $task . (!empty($options['comment']) ? "\nReviewer feedback to address: {$options['comment']}" : '');
        }
        if (!empty($options['instructions'])) {
            $task .= "\nAdditional instructions from the curriculum team: {$options['instructions']}";
        }
        $parts[] = "=== TASK ===\n" . $task;

        return new AiRequest($system, implode("\n\n", $parts), $schema, 0.5, 24576);
    }

    // ---- Validation ----------------------------------------------------------

    /** @return array{0: ?array, 1: array} normalised payload (null when invalid) and reasons */
    public function validateLesson(array $data): array
    {
        $reasons = [];
        $strings = fn ($list) => collect(is_array($list) ? $list : [])->map(fn ($v) => trim((string) $v))->filter()->values()->all();
        $payload = [
            'competency_area' => trim((string) ($data['competency_area'] ?? '')),
            'operational_boundary' => trim((string) ($data['operational_boundary'] ?? '')),
            'objectives' => $strings($data['objectives'] ?? []),
            'terminology' => $strings($data['terminology'] ?? []),
            'cards' => collect($data['cards'] ?? [])->map(fn ($c) => [
                'heading' => trim((string) ($c['heading'] ?? '')),
                'body' => trim((string) ($c['body'] ?? '')),
                'type' => ($c['type'] ?? 'text') === 'warning' ? 'warning' : 'text',
            ])->values()->all(),
            'scenarios' => collect($data['scenarios'] ?? [])->map(fn ($s) => [
                'title' => trim((string) ($s['title'] ?? '')),
                'description' => trim((string) ($s['description'] ?? '')),
            ])->values()->all(),
            'summary' => $strings($data['summary'] ?? []),
        ];

        foreach (self::LESSON_LIMITS as $field => [$min, $max]) {
            $n = count($payload[$field]);
            if ($n < $min || $n > $max) {
                $reasons[] = "{$field}: expected {$min}-{$max}, got {$n}.";
            }
        }
        if ($payload['competency_area'] === '') {
            $reasons[] = 'competency_area is missing.';
        }
        if ($payload['terminology'] === []) {
            $reasons[] = 'terminology is missing.';
        }
        if (collect($payload['cards'])->contains(fn ($c) => $c['heading'] === '' || $c['body'] === '')) {
            $reasons[] = 'Every lesson card needs a heading and a body.';
        }
        if (!collect($payload['cards'])->contains('type', 'warning')) {
            $reasons[] = 'A warning card stating the operational boundary is required.';
        }
        if (collect($payload['scenarios'])->contains(fn ($s) => $s['title'] === '' || $s['description'] === '')) {
            $reasons[] = 'Every scenario needs a title and a description.';
        }

        return [$reasons ? null : $payload, $reasons];
    }

    /** @return array{0: ?array, 1: array} */
    public function validateChecks(array $data, int $expected): array
    {
        $reasons = [];
        $checks = collect($data['knowledge_checks'] ?? [])->map(fn ($c) => [
            'question' => trim((string) ($c['question'] ?? '')),
            'suggested_answer' => trim((string) ($c['suggested_answer'] ?? '')),
        ])->values();

        if ($checks->isEmpty()) {
            $reasons[] = 'No knowledge checks were returned.';
        }
        if ($checks->contains(fn ($c) => mb_strlen($c['question']) < 10 || mb_strlen($c['suggested_answer']) < 10)) {
            $reasons[] = 'Every knowledge check needs a question and a suggested answer.';
        }
        if ($checks->pluck('question')->map(fn ($q) => mb_strtolower($q))->unique()->count() !== $checks->count()) {
            $reasons[] = 'Knowledge checks must not repeat.';
        }
        $checks = $checks->take(max($expected, 1));

        return [$reasons ? null : ['knowledge_checks' => $checks->all()], $reasons];
    }

    // ---- Persistence -----------------------------------------------------------

    protected function create(AiGenerationRun $run, TrainingModule $module, string $kind, string $lang, array $payload): void
    {
        $draft = ContentDraft::create([
            'training_module_id' => $module->id,
            'lang' => $lang,
            'kind' => $kind,
            'payload' => $payload,
            'status' => 'draft',
            'review_stage' => 'sme1',
            'source' => 'ai',
            'ai_generation_run_id' => $run->id,
        ]);

        ContentReview::create([
            'content_draft_id' => $draft->id,
            'action' => 'generated',
            'reviewer_id' => $run->requested_by,
            'comment' => "Generated by {$run->provider} ({$run->model}), run #{$run->id}.",
        ]);
    }

    protected function replace(AiGenerationRun $run, ContentDraft $draft, array $payload): void
    {
        $stage = $draft->review_stage;
        $before = $draft->payload;
        $draft->update(['payload' => $payload, 'status' => 'draft', 'review_stage' => 'sme1', 'ai_generation_run_id' => $run->id]);

        ContentReview::create([
            'content_draft_id' => $draft->id,
            'stage' => $stage,
            'action' => 'regenerated',
            'reviewer_id' => $run->requested_by,
            'comment' => "Regenerated by {$run->provider} ({$run->model}), run #{$run->id}. Review restarts at SME level 1.",
            'changes' => ['payload' => ['from' => $before, 'to' => $payload]],
        ]);
    }
}
