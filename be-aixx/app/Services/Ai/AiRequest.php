<?php

namespace App\Services\Ai;

/**
 * A provider-neutral request for structured output. $schema uses a small JSON-schema
 * subset (type, properties, required, items, enum, description) that every driver maps.
 */
final class AiRequest
{
    public function __construct(
        public readonly string $system,
        public readonly string $prompt,
        public readonly array $schema,
        public readonly float $temperature = 0.4,
        public readonly int $maxOutputTokens = 16384,
    ) {
    }
}
