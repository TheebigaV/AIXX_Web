<?php

/*
| AI providers for the Module Creator. Each provider row in ai_providers is
| created from these defaults the first time it is used; admins then manage the
| model, key, prices, budget and enabled flag through /api/admin/ai/providers.
| Adding a provider (OpenAI, Claude, ...) = a driver class implementing
| App\Services\Ai\AiDriver, registered under 'drivers', plus an entry here.
*/

return [
    'default' => env('AI_DEFAULT_PROVIDER', 'gemini'),

    'drivers' => [
        'gemini' => App\Services\Ai\GeminiDriver::class,
    ],

    'providers' => [
        'gemini' => [
            'driver' => 'gemini',
            'label' => 'Google Gemini',
            'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
            'api_key' => env('GEMINI_API_KEY'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            // USD per 1M tokens; check current provider pricing and adjust in Admin.
            'input_cost_per_million' => 0.30,
            'output_cost_per_million' => 2.50,
        ],
    ],

    'timeout' => (int) env('AI_TIMEOUT_SECONDS', 120),

    'max_questions_per_run' => 20,
];
