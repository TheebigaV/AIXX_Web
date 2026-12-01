<?php

namespace App\Services\Ai;

use App\Models\AiProvider;

/** Resolves provider rows (created from config/ai.php on first use) and their drivers. */
class AiManager
{
    /** Known provider names: those in config plus any rows admins created. */
    public function names(): array
    {
        return collect(array_keys(config('ai.providers', [])))->merge(AiProvider::pluck('name'))->unique()->values()->all();
    }

    public function provider(string $name): ?AiProvider
    {
        $defaults = config("ai.providers.{$name}");
        if (!$defaults) {
            return AiProvider::where('name', $name)->first();
        }

        return AiProvider::firstOrCreate(['name' => $name], [
            'driver' => $defaults['driver'],
            'label' => $defaults['label'],
            'model' => $defaults['model'],
            'is_enabled' => true,
            'is_default' => $name === config('ai.default'),
            'input_cost_per_million' => $defaults['input_cost_per_million'] ?? 0,
            'output_cost_per_million' => $defaults['output_cost_per_million'] ?? 0,
        ]);
    }

    /** All provider rows, creating any configured ones that do not exist yet. */
    public function all()
    {
        foreach ($this->names() as $name) {
            $this->provider($name);
        }

        return AiProvider::orderBy('name')->get();
    }

    /** The requested provider, else the admin-chosen default, else config('ai.default'). */
    public function resolve(?string $name = null): ?AiProvider
    {
        if ($name) {
            return $this->provider($name);
        }

        return $this->all()->firstWhere('is_default', true) ?? $this->provider((string) config('ai.default'));
    }

    public function driver(AiProvider $provider): AiDriver
    {
        $class = config("ai.drivers.{$provider->driver}");
        if (!$class) {
            throw new AiException("No driver is installed for '{$provider->driver}'.");
        }

        return app($class);
    }
}
