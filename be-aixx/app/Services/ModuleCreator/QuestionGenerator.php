<?php

namespace App\Services\ModuleCreator;

use App\Models\AiGenerationRun;
use App\Models\QuestionReview;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use App\Services\Ai\AiException;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Generates draft MCQs for a module (or regenerates one question) from the module's
 * own curriculum content. Everything the provider returns is validated; only complete,
 * non-duplicate questions whose references point at supplied curriculum sections are
 * saved, always as drafts waiting for SME level 1 review.
 */
class QuestionGenerator
{
    public const PROMPT_VERSION = 'mcq-v1';

    protected const LETTERS = ['A', 'B', 'C', 'D'];

    public function __construct(protected AiManager $ai)
    {
    }

    /** Execute a queued run. Never throws for provider problems: the run records the failure. */
    public function execute(AiGenerationRun $run): void
    {
        $run->update(['status' => 'running', 'started_at' => now()]);
        $provider = $run->aiProvider;
        $module = $run->module()->with('training')->first();
        $target = $run->training_question_id ? TrainingQuestion::find($run->training_question_id) : null;

        try {
            if (!$provider) {
                throw new AiException('The AI provider for this run no longer exists.');
            }
            if ($run->kind === AiGenerationRun::KIND_REGENERATION && !$target) {
                throw new AiException('The question to regenerate no longer exists.');
            }

            $context = $this->context($module);
            $request = $run->kind === AiGenerationRun::KIND_REGENERATION
                ? $this->regenerationRequest($module, $context, $target, (string) ($run->options['comment'] ?? ''))
                : $this->moduleRequest($module, $context, $run->requested_count, $run->options ?? []);

            $response = $this->ai->driver($provider)->generateJson($provider, $request);
            $existing = TrainingQuestion::where('training_module_id', $module->id)
                ->when($target, fn ($q) => $q->where('id', '!=', $target->id))
                ->whereNotIn('status', ['rejected', 'archived'])
                ->pluck('question');
            [$valid, $rejected] = $this->validate($response->data['questions'] ?? null, $context, $existing);

            if ($run->kind === AiGenerationRun::KIND_REGENERATION) {
                $valid = array_slice($valid, 0, 1);
            } else {
                $valid = array_slice($valid, 0, $run->requested_count);
            }

            DB::transaction(function () use ($run, $module, $target, $valid) {
                foreach ($valid as $values) {
                    $target ? $this->replaceContent($run, $target, $values) : $this->createDraft($run, $module, $values);
                }
            });

            $failed = $valid === [];
            $run->update([
                'status' => $failed ? 'failed' : 'completed',
                'error' => $failed ? 'The provider returned no question that passed validation.' : null,
                'created_count' => count($valid),
                'rejected_count' => count($rejected),
                'rejected_items' => $rejected ?: null,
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

    // ---- Prompt ----------------------------------------------------------

    /**
     * The module's curriculum material, the reference sections a question may cite,
     * and the competency tags already used in the course.
     */
    public function context(TrainingModule $module): array
    {
        $training = $module->training;
        $content = $module->contents()->where('lang', 'en')->first();
        $profile = $training->profiles()->where('lang', 'en')->first();
        $moduleLabel = "Module {$module->module_index}: {$module->title}";
        $referenceTitle = trim($training->name . ' - Master Curriculum' . ($profile?->version ? " v{$profile->version}" : ''));

        $sections = [$moduleLabel];
        $lines = ["COURSE: {$training->name}", "MODULE: {$moduleLabel}"];
        if ($profile?->boundary_statement) {
            $lines[] = "COURSE BOUNDARY: {$profile->boundary_statement}";
        }

        if ($content) {
            if ($content->competency_area) {
                $lines[] = "COMPETENCY AREA: {$content->competency_area}";
            }
            if ($content->operational_boundary) {
                $lines[] = "MODULE BOUNDARY: {$content->operational_boundary}";
            }
            $lines[] = "LEARNING OBJECTIVES:\n- " . implode("\n- ", $content->objectives ?? []);
            $lines[] = "TERMINOLOGY: " . implode(', ', $content->terminology ?? []);
            foreach ($content->cards ?? [] as $card) {
                $heading = trim((string) ($card['heading'] ?? ''));
                if ($heading !== '') {
                    $sections[] = "{$moduleLabel} - {$heading}";
                }
                $lines[] = "SECTION \"" . ($heading ?: 'Note') . "\":\n" . trim((string) ($card['body'] ?? ''));
            }
            foreach (array_values($content->scenarios ?? []) as $i => $scenario) {
                $lines[] = 'SCENARIO ' . ($i + 1) . ': ' . trim((string) ($scenario['description'] ?? ''));
            }
            if ($content->summary) {
                $sections[] = "{$moduleLabel} - Summary";
                $lines[] = "SUMMARY:\n- " . implode("\n- ", $content->summary);
            }
        } else {
            $lines[] = "STUDY NOTES:\n" . trim((string) $module->study_notes);
        }

        $tags = TrainingQuestion::whereHas('module', fn ($q) => $q->where('training_id', $training->id))
            ->whereNotNull('competency_tag')->distinct()->pluck('competency_tag')
            ->merge(collect($profile?->competency_areas ?? [])->pluck('area'))
            ->filter()->unique()->values()->all();

        return [
            'material' => implode("\n\n", $lines),
            'reference_title' => $referenceTitle,
            'sections' => array_values(array_unique($sections)),
            'competency_tags' => $tags,
        ];
    }

    protected function system(): string
    {
        return implode("\n", [
            'You write multiple-choice assessment questions for AIXX Academy professional training courses.',
            'Work only from the course material in the user message. Do not add facts, figures, procedures, regulations,',
            'or aircraft-, airline- or operator-specific data that the material does not contain, and stay inside the course boundary.',
            'Each question tests one learning objective, has exactly four options A-D with exactly one correct answer,',
            'uses plausible distractors of similar length, and avoids "all of the above", "none of the above", negatives and trick wording.',
            'For every option write a short explanation: why the correct option is right, and why each other option is wrong.',
            'Cite only the supplied curriculum: each reference uses the exact reference title and one section label from the list given.',
            'Return JSON only.',
        ]);
    }

    protected function shared(array $context, Collection $existing): string
    {
        return implode("\n\n", [
            "=== COURSE MATERIAL ===\n" . $context['material'],
            "=== REFERENCES ===\nReference title (use exactly): {$context['reference_title']}\nAllowed section labels (use exactly):\n- " . implode("\n- ", $context['sections']),
            "=== COMPETENCY TAGS ===\nPrefer one of: " . ($context['competency_tags'] ? implode('; ', $context['competency_tags']) : '(none yet; use a short competency name from the material)'),
            "=== EXISTING QUESTIONS (do not repeat or paraphrase) ===\n" . ($existing->isEmpty() ? '(none)' : '- ' . $existing->implode("\n- ")),
        ]);
    }

    public function moduleRequest(TrainingModule $module, array $context, int $count, array $options): AiRequest
    {
        $existing = TrainingQuestion::where('training_module_id', $module->id)->whereNotIn('status', ['rejected', 'archived'])->pluck('question');
        $mix = $this->difficultyMix($count, $options['difficulty'] ?? null);
        $task = "=== TASK ===\nWrite {$count} new questions for this module: {$mix['easy']} easy, {$mix['medium']} medium, {$mix['hard']} hard."
            . ' Cover different objectives and sections.'
            . (($options['bank'] ?? 'module') === 'certification'
                ? ' These are for the final certification exam: prefer applied, scenario-based questions that test understanding rather than recall.'
                : '')
            . (!empty($options['instructions']) ? "\nAdditional instructions from the curriculum team: {$options['instructions']}" : '');

        return new AiRequest($this->system(), $this->shared($context, $existing) . "\n\n" . $task, $this->schema());
    }

    public function regenerationRequest(TrainingModule $module, array $context, TrainingQuestion $question, string $comment): AiRequest
    {
        $existing = TrainingQuestion::where('training_module_id', $module->id)->where('id', '!=', $question->id)
            ->whereNotIn('status', ['rejected', 'archived'])->pluck('question');
        $current = json_encode([
            'question' => $question->question,
            'options' => array_combine(array_slice(self::LETTERS, 0, count($question->options)), array_values($question->options)),
            'correct_answer' => $question->correct_answer,
            'explanation' => $question->explanation,
            'difficulty' => $question->difficulty,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $task = "=== TASK ===\nRewrite this question as one improved question on the same objective"
            . ($question->difficulty ? " at {$question->difficulty} difficulty" : '') . ".\nCurrent question:\n{$current}"
            . ($comment !== '' ? "\nReviewer feedback to address: {$comment}" : '');

        return new AiRequest($this->system(), $this->shared($context, $existing) . "\n\n" . $task, $this->schema());
    }

    /** @return array{easy:int, medium:int, hard:int} */
    public function difficultyMix(int $count, ?array $requested): array
    {
        if ($requested && array_sum($requested) === $count) {
            return ['easy' => (int) ($requested['easy'] ?? 0), 'medium' => (int) ($requested['medium'] ?? 0), 'hard' => (int) ($requested['hard'] ?? 0)];
        }
        $easy = (int) round($count * 0.3);
        $hard = (int) round($count * 0.2);

        return ['easy' => $easy, 'medium' => $count - $easy - $hard, 'hard' => $hard];
    }

    protected function schema(): array
    {
        $letters = fn (string $what) => [
            'type' => 'object',
            'description' => $what,
            'properties' => collect(self::LETTERS)->mapWithKeys(fn ($l) => [$l => ['type' => 'string']])->all(),
            'required' => self::LETTERS,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => ['type' => 'string'],
                            'options' => $letters('Option text by letter'),
                            'correct_answer' => ['type' => 'string', 'enum' => self::LETTERS],
                            'explanation' => ['type' => 'string', 'description' => 'Why the correct answer is right'],
                            'option_explanations' => $letters('Why each option is right or wrong'),
                            'competency_tag' => ['type' => 'string'],
                            'difficulty' => ['type' => 'string', 'enum' => TrainingQuestion::DIFFICULTIES],
                            'references' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => ['title' => ['type' => 'string'], 'section' => ['type' => 'string']],
                                    'required' => ['title', 'section'],
                                ],
                            ],
                        ],
                        'required' => ['question', 'options', 'correct_answer', 'explanation', 'option_explanations', 'competency_tag', 'difficulty', 'references'],
                    ],
                ],
            ],
            'required' => ['questions'],
        ];
    }

    // ---- Validation --------------------------------------------------------

    /**
     * @return array{0: array<int, array>, 1: array<int, array{index:int, question:?string, reasons:array}>}
     *         Valid question values ready to save, and rejected items with reasons.
     */
    public function validate(mixed $items, array $context, Collection $existing): array
    {
        if (!is_array($items)) {
            return [[], [['index' => 0, 'question' => null, 'reasons' => ['The response has no "questions" list.']]]];
        }

        $seen = $existing->map(fn ($t) => $this->normalize((string) $t))->flip();
        $sections = collect($context['sections'])->mapWithKeys(fn ($s) => [$this->normalize($s) => $s]);
        $valid = [];
        $rejected = [];

        foreach (array_values($items) as $i => $item) {
            $reasons = [];
            $item = is_array($item) ? $item : [];
            $text = trim((string) ($item['question'] ?? ''));
            $options = collect(self::LETTERS)->map(fn ($l) => trim((string) ($item['options'][$l] ?? '')));
            $explanations = collect(self::LETTERS)->mapWithKeys(fn ($l) => [$l => trim((string) ($item['option_explanations'][$l] ?? ''))]);
            $correct = strtoupper(trim((string) ($item['correct_answer'] ?? '')));
            $difficulty = strtolower(trim((string) ($item['difficulty'] ?? '')));

            if (mb_strlen($text) < 10) {
                $reasons[] = 'Question text is missing or too short.';
            } elseif ($seen->has($this->normalize($text))) {
                $reasons[] = 'Duplicates an existing question.';
            }
            if ($options->contains('')) {
                $reasons[] = 'All four options are required.';
            } elseif ($options->map(fn ($o) => $this->normalize($o))->unique()->count() < 4) {
                $reasons[] = 'Options must be different from each other.';
            }
            if (!in_array($correct, self::LETTERS, true)) {
                $reasons[] = 'correct_answer must be A, B, C or D.';
            }
            if (trim((string) ($item['explanation'] ?? '')) === '') {
                $reasons[] = 'The correct-answer explanation is missing.';
            }
            if ($explanations->contains('')) {
                $reasons[] = 'Every option needs an explanation.';
            }
            if (!in_array($difficulty, TrainingQuestion::DIFFICULTIES, true)) {
                $reasons[] = 'difficulty must be easy, medium or hard.';
            }
            if (trim((string) ($item['competency_tag'] ?? '')) === '') {
                $reasons[] = 'competency_tag is missing.';
            }

            $references = collect($item['references'] ?? [])->map(fn ($r) => [
                'title' => trim((string) ($r['title'] ?? '')),
                'section' => $sections->get($this->normalize((string) ($r['section'] ?? ''))),
                'raw_section' => trim((string) ($r['section'] ?? '')),
            ]);
            if ($references->isEmpty()) {
                $reasons[] = 'At least one reference is required.';
            }
            foreach ($references as $ref) {
                if ($this->normalize($ref['title']) !== $this->normalize($context['reference_title']) || $ref['section'] === null) {
                    $reasons[] = "Reference \"{$ref['title']} / {$ref['raw_section']}\" is not a section of the supplied curriculum.";
                }
            }

            if ($reasons) {
                $rejected[] = ['index' => $i + 1, 'question' => $text ?: null, 'reasons' => $reasons];
                continue;
            }

            $seen->put($this->normalize($text), true);
            $valid[] = [
                'question' => $text,
                'options' => $options->all(),
                'correct_answer' => $correct,
                'explanation' => trim((string) $item['explanation']),
                'option_explanations' => $explanations->all(),
                'competency_tag' => trim((string) $item['competency_tag']),
                'difficulty' => $difficulty,
                'question_references' => $references->map(fn ($r) => ['title' => $context['reference_title'], 'section' => $r['section']])
                    ->unique('section')->values()->all(),
            ];
        }

        return [$valid, $rejected];
    }

    // ---- Persistence ---------------------------------------------------------

    protected function createDraft(AiGenerationRun $run, TrainingModule $module, array $values): void
    {
        $question = TrainingQuestion::create($values + [
            'training_module_id' => $module->id,
            'bank' => $run->options['bank'] ?? 'module',
            'status' => 'draft',
            'review_stage' => 'sme1',
            'source' => 'ai',
            'ai_generation_run_id' => $run->id,
        ]);

        QuestionReview::create([
            'training_question_id' => $question->id,
            'stage' => null,
            'action' => 'generated',
            'reviewer_id' => $run->requested_by,
            'comment' => "Generated by {$run->provider} ({$run->model}), run #{$run->id}.",
        ]);
    }

    protected function replaceContent(AiGenerationRun $run, TrainingQuestion $question, array $values): void
    {
        $changes = collect($values)->filter(fn ($v, $k) => $question->{$k} !== $v)
            ->map(fn ($v, $k) => ['from' => $question->{$k}, 'to' => $v])->all();
        $stage = $question->review_stage;

        $question->update($values + [
            'status' => 'draft',
            'review_stage' => 'sme1',
            'source' => 'ai',
            'ai_generation_run_id' => $run->id,
        ]);

        QuestionReview::create([
            'training_question_id' => $question->id,
            'stage' => $stage,
            'action' => 'regenerated',
            'reviewer_id' => $run->requested_by,
            'comment' => "Regenerated by {$run->provider} ({$run->model}), run #{$run->id}. Review restarts at SME level 1.",
            'changes' => $changes ?: null,
        ]);
    }

    protected function normalize(string $text): string
    {
        $text = str_replace(['“', '”', '‘', '’', '–', '—'], ['"', '"', "'", "'", '-', '-'], $text);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    }
}
