<?php

namespace App\Services\Ai;

use App\Models\AiProvider;

/** One AI vendor's API. Drivers return parsed JSON that matches the request's schema. */
interface AiDriver
{
    /** @throws AiException */
    public function generateJson(AiProvider $provider, AiRequest $request): AiResponse;
}
