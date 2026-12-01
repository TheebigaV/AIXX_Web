<?php

namespace App\Services\Ai;

final class AiResponse
{
    public function __construct(
        public readonly array $data,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly string $model,
    ) {
    }
}
