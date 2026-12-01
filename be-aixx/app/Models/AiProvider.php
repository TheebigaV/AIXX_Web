<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A centrally managed AI provider. The API key is stored encrypted, is never
 * serialised, and falls back to the provider's env key (config/ai.php) when empty.
 */
class AiProvider extends Model
{
    protected $fillable = [
        'name',
        'driver',
        'label',
        'model',
        'api_key',
        'base_url',
        'is_enabled',
        'is_default',
        'input_cost_per_million',
        'output_cost_per_million',
        'monthly_budget_usd',
        'settings',
    ];

    protected $hidden = ['api_key'];

    protected $casts = [
        'api_key' => 'encrypted',
        'is_enabled' => 'boolean',
        'is_default' => 'boolean',
        'input_cost_per_million' => 'float',
        'output_cost_per_million' => 'float',
        'monthly_budget_usd' => 'float',
        'settings' => 'array',
    ];

    public function runs()
    {
        return $this->hasMany(AiGenerationRun::class);
    }

    /** The key to call the provider with: the stored one, else the env fallback. */
    public function resolvedApiKey(): ?string
    {
        return $this->api_key ?: (config("ai.providers.{$this->name}.api_key") ?: null);
    }

    public function keySource(): ?string
    {
        return $this->api_key ? 'admin' : (config("ai.providers.{$this->name}.api_key") ? 'env' : null);
    }

    /** Last 4 characters only, for the admin screen. */
    public function keyHint(): ?string
    {
        $key = $this->resolvedApiKey();

        return $key ? '••••' . substr($key, -4) : null;
    }

    public function costFor(int $inputTokens, int $outputTokens): float
    {
        return round(($inputTokens * $this->input_cost_per_million + $outputTokens * $this->output_cost_per_million) / 1_000_000, 6);
    }

    public function spentThisMonth(): float
    {
        return (float) $this->runs()->where('created_at', '>=', now()->startOfMonth())->sum('cost_usd');
    }

    public function budgetExceeded(): bool
    {
        return $this->monthly_budget_usd !== null && $this->spentThisMonth() >= $this->monthly_budget_usd;
    }
}
