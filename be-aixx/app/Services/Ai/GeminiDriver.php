<?php

namespace App\Services\Ai;

use App\Models\AiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Google Gemini (Generative Language API, generateContent) with JSON-mode output
 * constrained by responseSchema. The key is sent in the x-goog-api-key header, never in the URL.
 */
class GeminiDriver implements AiDriver
{
    protected const RETRYABLE = [429, 500, 502, 503, 504];

    public function generateJson(AiProvider $provider, AiRequest $request): AiResponse
    {
        $key = $provider->resolvedApiKey();
        if (!$key) {
            throw new AiException('No API key is configured for Gemini.');
        }

        $base = rtrim($provider->base_url ?: (string) config('ai.providers.gemini.base_url'), '/');
        $url = "{$base}/models/{$provider->model}:generateContent";

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $key])
                ->acceptJson()
                ->timeout((int) config('ai.timeout', 120))
                ->retry(3, 2000, fn ($e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && in_array($e->response->status(), self::RETRYABLE, true)), throw: false)
                ->post($url, [
                    'systemInstruction' => ['parts' => [['text' => $request->system]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $request->prompt]]]],
                    'generationConfig' => [
                        'temperature' => $provider->settings['temperature'] ?? $request->temperature,
                        'maxOutputTokens' => $request->maxOutputTokens,
                        'responseMimeType' => 'application/json',
                        'responseSchema' => $this->schema($request->schema),
                    ],
                ]);
        } catch (ConnectionException $e) {
            throw new AiException('Could not reach Gemini: ' . $e->getMessage());
        }

        $usage = $response->json('usageMetadata') ?? [];
        $in = (int) ($usage['promptTokenCount'] ?? 0);
        $out = (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0);

        if ($response->failed()) {
            $message = $response->json('error.message') ?: "HTTP {$response->status()}";
            throw (new AiException("Gemini request failed: {$message}"))->withUsage($in, $out);
        }

        $candidate = $response->json('candidates.0') ?? [];
        $text = collect($candidate['content']['parts'] ?? [])->pluck('text')->filter()->implode('');
        if ($text === '') {
            $reason = $candidate['finishReason'] ?? $response->json('promptFeedback.blockReason') ?? 'empty response';
            throw (new AiException("Gemini returned no content ({$reason})."))->withUsage($in, $out);
        }

        $data = json_decode($text, true);
        if (!is_array($data)) {
            $cutOff = ($candidate['finishReason'] ?? '') === 'MAX_TOKENS' ? ' (output was cut off at the token limit)' : '';
            throw (new AiException("Gemini returned invalid JSON{$cutOff}."))->withUsage($in, $out);
        }

        return new AiResponse($data, $in, $out, (string) ($response->json('modelVersion') ?: $provider->model));
    }

    /** Map the neutral schema to Gemini's OpenAPI subset (upper-case type names, property ordering). */
    protected function schema(array $schema): array
    {
        $out = [];
        foreach ($schema as $key => $value) {
            $out[$key] = match ($key) {
                'type' => strtoupper($value),
                'properties' => array_map(fn ($p) => $this->schema($p), $value),
                'items' => $this->schema($value),
                default => $value,
            };
        }
        if (isset($schema['properties'])) {
            $out['propertyOrdering'] = array_keys($schema['properties']);
        }

        return $out;
    }
}
