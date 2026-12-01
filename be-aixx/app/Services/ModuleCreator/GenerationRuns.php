<?php

namespace App\Services\ModuleCreator;

use App\Jobs\RunAiGeneration;
use App\Models\AiGenerationRun;
use App\Models\ContentDraft;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use App\Models\User;
use App\Services\Ai\AiManager;

/** Checks provider availability, credentials and budget, then records and queues a generation run. */
class GenerationRuns
{
    public function __construct(protected AiManager $ai)
    {
    }

    public function queue(TrainingModule $module, ?User $user, string $kind, int $count, array $options = [], ?string $providerName = null, ?TrainingQuestion $question = null, ?ContentDraft $draft = null): AiGenerationRun
    {
        $provider = $this->ai->resolve($providerName);
        if (!$provider) {
            throw new ModuleCreatorException('ai_provider_unknown', "Unknown AI provider '{$providerName}'.", 422);
        }
        if (!$provider->is_enabled) {
            throw new ModuleCreatorException('ai_provider_disabled', "{$provider->label} is disabled by the AI administrator.", 422);
        }
        if (!config("ai.drivers.{$provider->driver}")) {
            throw new ModuleCreatorException('ai_provider_unavailable', "{$provider->label} is not integrated yet.", 422);
        }
        if (!$provider->resolvedApiKey()) {
            throw new ModuleCreatorException('ai_key_missing', "No API key is configured for {$provider->label}.", 422);
        }
        if ($provider->budgetExceeded()) {
            throw new ModuleCreatorException('ai_budget_exceeded', "The monthly AI budget for {$provider->label} has been reached.", 422, [
                'spent_usd' => round($provider->spentThisMonth(), 4),
                'monthly_budget_usd' => $provider->monthly_budget_usd,
            ]);
        }

        $run = AiGenerationRun::create([
            'kind' => $kind,
            'training_id' => $module->training_id,
            'training_module_id' => $module->id,
            'training_question_id' => $question?->id,
            'content_draft_id' => $draft?->id,
            'ai_provider_id' => $provider->id,
            'provider' => $provider->name,
            'model' => $provider->model,
            'prompt_version' => in_array($kind, AiGenerationRun::CONTENT_KINDS, true) ? ContentGenerator::PROMPT_VERSION : QuestionGenerator::PROMPT_VERSION,
            'status' => 'queued',
            'requested_count' => $count,
            'options' => $options ?: null,
            'requested_by' => $user?->id,
        ]);

        // After commit, so a worker never picks up a run that is not saved yet.
        RunAiGeneration::dispatch($run->id)->afterCommit();

        return $run;
    }
}
