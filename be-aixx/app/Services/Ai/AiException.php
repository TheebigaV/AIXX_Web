<?php

namespace App\Services\Ai;

use RuntimeException;

/** A provider call failed. Token counts are kept when the provider still billed the call. */
class AiException extends RuntimeException
{
    public int $inputTokens = 0;
    public int $outputTokens = 0;

    public function withUsage(int $input, int $output): static
    {
        $this->inputTokens = $input;
        $this->outputTokens = $output;

        return $this;
    }
}
