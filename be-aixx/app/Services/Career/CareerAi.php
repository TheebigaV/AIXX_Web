<?php

namespace App\Services\Career;

use App\Models\AiGenerationRun;
use App\Services\Ai\AiException;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiRequest;
use Throwable;

/**
 * Optional AI enrichment for career features (skill gaps, roadmaps, job requirements,
 * workforce plans). Uses the admin-controlled provider, budget and keys of the Module
 * Creator and logs every call to ai_generation_runs, so usage and cost stay in one report.
 * Never throws: callers get null and fall back to rule-based results.
 */
class CareerAi
{
    public const KIND_SKILL_GAP = 'career_skill_gap';
    public const KIND_ROADMAP = 'career_roadmap';
    public const KIND_JOB_REQUIREMENTS = 'job_requirements';
    public const KIND_COMPETENCY = 'career_competency';
    public const KIND_WORKFORCE_COMPETENCIES = 'workforce_competencies';
    public const KIND_WORKFORCE_PLAN = 'workforce_plan';
    public const PROMPT_VERSION = 'career-v1';

    protected const SYSTEM = 'You are a careful career-development and workforce-planning assistant for AIXX Academy, a Sri Lankan '
        . 'learning platform. Base every statement only on the data provided. Do not invent qualifications, employers, salaries '
        . 'or legal/regulatory requirements. Use plain, encouraging, professional English. Reply only with JSON matching the schema.';

    public ?string $lastError = null;

    public function __construct(protected AiManager $ai)
    {
    }

    /** True when a provider is enabled, integrated, has a key and is within budget. */
    public function available(): bool
    {
        try {
            $p = $this->ai->resolve();

            return $p && $p->is_enabled && config("ai.drivers.{$p->driver}") && $p->resolvedApiKey() && !$p->budgetExceeded();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array|null parsed JSON, or null when AI is unavailable or the call failed ($lastError says why). */
    public function json(string $kind, string $prompt, array $schema, array $context = []): ?array
    {
        $this->lastError = null;
        if (!$this->available()) {
            $this->lastError = 'AI is not configured or the monthly budget is reached.';

            return null;
        }

        $provider = $this->ai->resolve();
        $run = AiGenerationRun::create([
            'kind' => $kind,
            'ai_provider_id' => $provider->id,
            'provider' => $provider->name,
            'model' => $provider->model,
            'prompt_version' => self::PROMPT_VERSION,
            'status' => 'running',
            'requested_count' => 0,
            'student_id' => $context['student_id'] ?? null,
            'tenant_id' => $context['tenant_id'] ?? null,
            'started_at' => now(),
        ]);

        try {
            $response = $this->ai->driver($provider)->generateJson($provider, new AiRequest(self::SYSTEM, $prompt, $schema, 0.3, 8192));
            $run->update([
                'status' => 'completed',
                'model' => $response->model,
                'input_tokens' => $response->inputTokens,
                'output_tokens' => $response->outputTokens,
                'cost_usd' => $provider->costFor($response->inputTokens, $response->outputTokens),
                'completed_at' => now(),
            ]);

            return $response->data;
        } catch (Throwable $e) {
            $in = $e instanceof AiException ? $e->inputTokens : 0;
            $out = $e instanceof AiException ? $e->outputTokens : 0;
            $run->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'input_tokens' => $in,
                'output_tokens' => $out,
                'cost_usd' => $provider->costFor($in, $out),
                'completed_at' => now(),
            ]);
            $this->lastError = 'The AI provider could not complete the request.';

            return null;
        }
    }
}
