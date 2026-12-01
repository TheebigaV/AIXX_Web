<?php

namespace App\Jobs;

use App\Models\AiGenerationRun;
use App\Services\ModuleCreator\ContentGenerator;
use App\Services\ModuleCreator\QuestionGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs one Module Creator generation in the background. Single try: the driver
 * already retries transient errors, and a blind job retry could pay for the call twice.
 */
class RunAiGeneration implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $runId)
    {
    }

    public function handle(QuestionGenerator $questions, ContentGenerator $content): void
    {
        $run = AiGenerationRun::find($this->runId);
        if (!$run || $run->status !== 'queued') {
            return;
        }

        in_array($run->kind, AiGenerationRun::CONTENT_KINDS, true) ? $content->execute($run) : $questions->execute($run);
    }

    public function failed(\Throwable $e): void
    {
        AiGenerationRun::whereKey($this->runId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'error' => 'The generation job stopped unexpectedly: ' . $e->getMessage(), 'completed_at' => now()]);
    }
}
