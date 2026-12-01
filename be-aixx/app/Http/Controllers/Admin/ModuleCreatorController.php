<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGenerationRun;
use App\Models\AiProvider;
use App\Models\TrainingModule;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Services\ModuleCreator\GenerationRuns;
use App\Services\ModuleCreator\Governance;
use App\Services\ModuleCreator\ModuleCreatorException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Module Creator: AI-assisted question generation for any course, plus central control
 * of AI providers (model, credentials, prices, budgets) and usage reporting.
 * Generated questions are always drafts; see QuestionReviewController for the review workflow.
 */
class ModuleCreatorController extends Controller
{
    public function __construct(protected AiManager $ai, protected GenerationRuns $runs)
    {
    }

    /** GET /api/admin/module-creator/capabilities — The signed-in admin's Module Creator permissions. */
    public function capabilities(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['success' => true, 'data' => [
            'permissions' => collect(Governance::PERMISSIONS)->filter(fn ($p) => Governance::allows($user, $p))->values(),
            'stages' => collect(Governance::STAGE_LABELS)->map(fn ($label, $stage) => [
                'stage' => $stage,
                'label' => $label,
                'can_act' => Governance::allows($user, Governance::STAGES[$stage]),
            ])->values(),
            'max_questions_per_run' => (int) config('ai.max_questions_per_run', 20),
        ]]);
    }

    /**
     * POST /api/admin/training-modules/{id}/ai-generate — Queue draft MCQ generation for a module.
     * {count, difficulty?: {easy, medium, hard}, instructions?, provider?}
     */
    public function generate(int $id, Request $request): JsonResponse
    {
        $user = $this->requirePermission($request, Governance::AI_GENERATE);
        $module = TrainingModule::with('training')->findOrFail($id);
        $max = (int) config('ai.max_questions_per_run', 20);

        $data = $request->validate([
            'count' => "required|integer|min:1|max:{$max}",
            'difficulty' => 'sometimes|array',
            'difficulty.easy' => 'required_with:difficulty|integer|min:0',
            'difficulty.medium' => 'required_with:difficulty|integer|min:0',
            'difficulty.hard' => 'required_with:difficulty|integer|min:0',
            'instructions' => 'nullable|string|max:2000',
            'provider' => 'nullable|string|max:50',
            'bank' => 'sometimes|in:module,certification',
        ]);
        if (isset($data['difficulty']) && array_sum($data['difficulty']) !== (int) $data['count']) {
            return response()->json(['success' => false, 'message' => 'The difficulty mix must add up to count.'], 422);
        }

        $run = $this->runs->queue($module, $user, AiGenerationRun::KIND_MODULE_MCQS, (int) $data['count'], array_filter([
            'difficulty' => $data['difficulty'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            'bank' => $data['bank'] ?? 'module',
        ]), $data['provider'] ?? null);

        return response()->json(['success' => true, 'data' => $this->runPayload($run->fresh())], 202);
    }

    /** GET /api/admin/ai/generation-runs?training_id=&module_id=&status=&kind= */
    public function runs(Request $request): JsonResponse
    {
        $this->requireAnyPermission($request, [Governance::AI_GENERATE, Governance::AI_MANAGE]);

        $page = AiGenerationRun::query()
            ->when($request->filled('training_id'), fn ($q) => $q->where('training_id', $request->integer('training_id')))
            ->when($request->filled('module_id'), fn ($q) => $q->where('training_module_id', $request->integer('module_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->query('kind')))
            ->with(['module:id,training_id,module_index,title', 'requester:id,name'])
            ->latest('id')
            ->paginate((int) $request->get('per_page', 20));
        $page->setCollection($page->getCollection()->map(fn (AiGenerationRun $r) => $this->runPayload($r)));

        return response()->json(['success' => true, 'data' => $page]);
    }

    /** GET /api/admin/ai/generation-runs/{id} — Run detail with the questions it created and the items it rejected. */
    public function run(int $id, Request $request): JsonResponse
    {
        $this->requireAnyPermission($request, [Governance::AI_GENERATE, Governance::AI_MANAGE]);
        $run = AiGenerationRun::with(['module:id,training_id,module_index,title', 'requester:id,name'])->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->runPayload($run) + [
            'rejected_items' => $run->rejected_items ?? [],
            'questions' => $run->questions()->get(['id', 'bank', 'question', 'status', 'review_stage', 'difficulty']),
            'content_drafts' => $run->contentDrafts()->get(['id', 'kind', 'lang', 'status', 'review_stage']),
        ]]);
    }

    // ---- Providers, credentials, budgets ------------------------------------

    /** GET /api/admin/ai/providers */
    public function providers(Request $request): JsonResponse
    {
        $this->requirePermission($request, Governance::AI_MANAGE);

        return response()->json(['success' => true, 'data' => $this->ai->all()->map(fn (AiProvider $p) => $this->providerPayload($p))->values()]);
    }

    /**
     * PUT /api/admin/ai/providers/{name} — Model, key, prices, budget, enabled and default flags.
     * api_key: a new key replaces the stored one; null clears it (env fallback); omit to keep. Never returned.
     */
    public function updateProvider(string $name, Request $request): JsonResponse
    {
        $user = $this->requirePermission($request, Governance::AI_MANAGE);
        $provider = $this->ai->provider($name);
        if (!$provider) {
            return response()->json(['success' => false, 'message' => "Unknown AI provider '{$name}'."], 404);
        }

        $data = $request->validate([
            'label' => 'sometimes|string|max:100',
            'model' => 'sometimes|string|max:100|regex:/^[A-Za-z0-9._\-\/]+$/',
            'api_key' => 'sometimes|nullable|string|max:500',
            'base_url' => 'sometimes|nullable|url:https|max:255',
            'is_enabled' => 'sometimes|boolean',
            'is_default' => 'sometimes|boolean',
            'input_cost_per_million' => 'sometimes|numeric|min:0|max:10000',
            'output_cost_per_million' => 'sometimes|numeric|min:0|max:10000',
            'monthly_budget_usd' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'settings' => 'sometimes|array',
            'settings.temperature' => 'sometimes|numeric|min:0|max:2',
        ]);

        DB::transaction(function () use ($provider, $data) {
            if (!empty($data['is_default'])) {
                AiProvider::where('id', '!=', $provider->id)->update(['is_default' => false]);
            }
            $provider->fill($data)->save();
        });

        activity()->causedBy($user)->performedOn($provider)->withProperties([
            'changed' => array_values(array_diff(array_keys($data), ['api_key'])),
            'api_key_changed' => array_key_exists('api_key', $data),
        ])->log('ai_provider_updated');

        return response()->json(['success' => true, 'data' => $this->providerPayload($provider->fresh())]);
    }

    /** GET /api/admin/ai/usage?month=YYYY-MM — Runs, tokens and cost per provider and per requester. */
    public function usage(Request $request): JsonResponse
    {
        $this->requirePermission($request, Governance::AI_MANAGE);
        $request->validate(['month' => 'sometimes|date_format:Y-m']);
        $start = $request->filled('month') ? now()->createFromFormat('Y-m-d', $request->query('month') . '-01')->startOfMonth() : now()->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $runs = AiGenerationRun::whereBetween('created_at', [$start, $end])->get();
        $sum = fn ($rs) => [
            'runs' => $rs->count(),
            'completed' => $rs->where('status', 'completed')->count(),
            'failed' => $rs->where('status', 'failed')->count(),
            'questions_created' => $rs->sum('created_count'),
            'input_tokens' => $rs->sum('input_tokens'),
            'output_tokens' => $rs->sum('output_tokens'),
            'cost_usd' => round($rs->sum('cost_usd'), 4),
        ];
        $users = User::whereIn('id', $runs->pluck('requested_by')->filter()->unique())->pluck('name', 'id');

        return response()->json(['success' => true, 'data' => [
            'month' => $start->format('Y-m'),
            'totals' => $sum($runs),
            'by_provider' => $this->ai->all()->map(fn (AiProvider $p) => ['provider' => $p->name, 'monthly_budget_usd' => $p->monthly_budget_usd] + $sum($runs->where('provider', $p->name)))->values(),
            'by_requester' => $runs->groupBy('requested_by')->map(fn ($rs, $id) => ['user_id' => $id ?: null, 'name' => $users[$id] ?? null] + $sum($rs))->values(),
        ]]);
    }

    // ------------------------------------------------------------------------

    protected function runPayload(AiGenerationRun $r): array
    {
        $r->loadMissing(['module:id,training_id,module_index,title', 'requester:id,name']);

        return [
            'id' => $r->id,
            'kind' => $r->kind,
            'status' => $r->status,
            'training_id' => $r->training_id,
            'module' => $r->module ? ['id' => $r->module->id, 'module_index' => $r->module->module_index, 'title' => $r->module->title] : null,
            'question_id' => $r->training_question_id,
            'provider' => $r->provider,
            'model' => $r->model,
            'prompt_version' => $r->prompt_version,
            'requested_count' => $r->requested_count,
            'created_count' => $r->created_count,
            'rejected_count' => $r->rejected_count,
            'options' => $r->options,
            'input_tokens' => $r->input_tokens,
            'output_tokens' => $r->output_tokens,
            'cost_usd' => round($r->cost_usd, 6),
            'error' => $r->error,
            'requested_by' => $r->requester ? ['id' => $r->requester->id, 'name' => $r->requester->name] : null,
            'created_at' => $r->created_at?->toIso8601String(),
            'completed_at' => $r->completed_at?->toIso8601String(),
        ];
    }

    protected function providerPayload(AiProvider $p): array
    {
        return [
            'name' => $p->name,
            'label' => $p->label,
            'driver' => $p->driver,
            'integrated' => (bool) config("ai.drivers.{$p->driver}"),
            'model' => $p->model,
            'base_url' => $p->base_url,
            'is_enabled' => $p->is_enabled,
            'is_default' => $p->is_default,
            'api_key_set' => $p->resolvedApiKey() !== null,
            'api_key_source' => $p->keySource(),
            'api_key_hint' => $p->keyHint(),
            'input_cost_per_million' => $p->input_cost_per_million,
            'output_cost_per_million' => $p->output_cost_per_million,
            'monthly_budget_usd' => $p->monthly_budget_usd,
            'spent_this_month_usd' => round($p->spentThisMonth(), 4),
            'budget_exceeded' => $p->budgetExceeded(),
            'settings' => $p->settings ?? (object) [],
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    protected function user(Request $request): User
    {
        $user = $request->user();
        if (!$user instanceof User) {
            throw new ModuleCreatorException('forbidden', 'Admin access required.', 403);
        }

        return $user;
    }

    protected function requirePermission(Request $request, string $permission): User
    {
        $user = $this->user($request);
        if (!Governance::allows($user, $permission)) {
            throw ModuleCreatorException::forbidden($permission);
        }

        return $user;
    }

    protected function requireAnyPermission(Request $request, array $permissions): User
    {
        $user = $this->user($request);
        if (!collect($permissions)->contains(fn ($p) => Governance::allows($user, $p))) {
            throw ModuleCreatorException::forbidden($permissions[0]);
        }

        return $user;
    }
}
