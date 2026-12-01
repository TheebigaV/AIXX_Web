<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGenerationRun;
use App\Models\ContentDraft;
use App\Models\ContentReview;
use App\Models\TrainingModule;
use App\Models\User;
use App\Services\ModuleCreator\ContentGenerator;
use App\Services\ModuleCreator\ContentPublisher;
use App\Services\ModuleCreator\GenerationRuns;
use App\Services\ModuleCreator\Governance;
use App\Services\ModuleCreator\ModuleCreatorException;
use App\Services\ModuleCreator\ReviewWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * AI-drafted lesson content and knowledge checks. Drafts go through the same SME level 1,
 * SME level 2, ECS and content-release workflow as questions; publishing writes them into
 * the live module (module_contents / knowledge_checks).
 */
class ContentDraftController extends Controller
{
    public function __construct(
        protected ReviewWorkflow $workflow,
        protected GenerationRuns $runs,
        protected ContentGenerator $generator,
        protected ContentPublisher $publisher,
    ) {
    }

    /**
     * POST /api/admin/training-modules/{id}/ai-generate-content
     * {kind: lesson | knowledge_checks, lang?, count? (knowledge checks, 1-10), source_text?, instructions?, provider?}
     */
    public function generate(int $id, Request $request): JsonResponse
    {
        $user = $this->user($request);
        if (!Governance::allows($user, Governance::AI_GENERATE)) {
            throw ModuleCreatorException::forbidden(Governance::AI_GENERATE);
        }
        $module = TrainingModule::with('training')->findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(ContentDraft::KINDS)],
            'lang' => 'sometimes|string|max:10|alpha_dash',
            'count' => 'sometimes|integer|min:1|max:10',
            'source_text' => 'nullable|string|max:60000',
            'instructions' => 'nullable|string|max:2000',
            'provider' => 'nullable|string|max:50',
        ]);
        if (!$this->generator->hasSource($module, $data['source_text'] ?? null)) {
            throw new ModuleCreatorException('source_required', 'This module has no lesson content or study notes yet. Paste the curriculum text for it in source_text.', 422);
        }

        $kind = $data['kind'] === 'knowledge_checks' ? AiGenerationRun::KIND_KNOWLEDGE_CHECKS : AiGenerationRun::KIND_LESSON;
        $run = $this->runs->queue($module, $user, $kind, 1, array_filter([
            'lang' => $data['lang'] ?? 'en',
            'count' => $data['count'] ?? null,
            'source_text' => $data['source_text'] ?? null,
            'instructions' => $data['instructions'] ?? null,
        ]), $data['provider'] ?? null);

        $run = $run->fresh();

        return response()->json(['success' => true, 'data' => [
            'run' => ['id' => $run->id, 'kind' => $run->kind, 'status' => $run->status, 'error' => $run->error, 'cost_usd' => round($run->cost_usd, 6)],
            'draft' => ($draft = $run->contentDrafts()->first()) ? $this->payload($draft, $user) : null,
        ]], 202);
    }

    /** GET /api/admin/content-drafts?training_id=&module_id=&kind=&status=&lang= (default: still in review) */
    public function index(Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $statuses = $request->filled('status') ? explode(',', (string) $request->query('status')) : ['draft', 'in_review', 'approved'];

        $page = ContentDraft::query()
            ->with('module:id,training_id,module_index,title')
            ->whereIn('status', $statuses)
            ->when($request->filled('training_id'), fn ($q) => $q->whereHas('module', fn ($m) => $m->where('training_id', $request->integer('training_id'))))
            ->when($request->filled('module_id'), fn ($q) => $q->where('training_module_id', $request->integer('module_id')))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->query('kind')))
            ->when($request->filled('lang'), fn ($q) => $q->where('lang', $request->query('lang')))
            ->latest('id')
            ->paginate((int) $request->get('per_page', 20));
        $page->setCollection($page->getCollection()->map(fn (ContentDraft $d) => $this->payload($d, $user)));

        return response()->json(['success' => true, 'data' => $page]);
    }

    /** GET /api/admin/content-drafts/{id} — Draft, the live content it would replace, review trail, allowed actions. */
    public function show(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $draft = ContentDraft::with('module:id,training_id,module_index,title')->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->payload($draft, $user, true)]);
    }

    /** PUT /api/admin/content-drafts/{id} — {payload, comment}. Restarts review at SME level 1. */
    public function update(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $draft = ContentDraft::findOrFail($id);
        $data = $request->validate([
            'payload' => 'required|array',
            'comment' => 'nullable|string|max:2000',
        ]);

        [$payload, $reasons] = $draft->kind === 'knowledge_checks'
            ? $this->generator->validateChecks($data['payload'], count($data['payload']['knowledge_checks'] ?? []))
            : $this->generator->validateLesson($data['payload']);
        if ($payload === null) {
            return response()->json(['success' => false, 'code' => 'invalid_payload', 'message' => 'The content is incomplete.', 'reasons' => $reasons], 422);
        }
        if ($draft->kind === 'lesson') {
            // Keep uploaded scenario images that the editor sent back.
            $payload['scenarios'] = collect($payload['scenarios'])->values()
                ->map(fn ($s, $i) => $s + array_filter(['image_url' => $data['payload']['scenarios'][$i]['image_url'] ?? null]))->all();
        }

        $draft = $this->workflow->edit($draft, $user, ['payload' => $payload], $data['comment'] ?? null);

        return response()->json(['success' => true, 'data' => $this->payload($draft, $user, true)]);
    }

    /** POST /api/admin/content-drafts/{id}/review — {decision: approve | reject | request_regeneration, comment}. */
    public function review(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $data = $request->validate([
            'decision' => ['required', Rule::in(ReviewWorkflow::DECISIONS)],
            'comment' => 'nullable|string|max:2000',
        ]);
        $draft = ContentDraft::findOrFail($id);
        $result = $this->workflow->review($draft, $user, $data['decision'], $data['comment'] ?? null);

        if ($result instanceof AiGenerationRun) {
            $result = $result->fresh();
            return response()->json(['success' => true, 'data' => [
                'regeneration_run' => ['id' => $result->id, 'status' => $result->status, 'error' => $result->error],
                'draft' => $this->payload($draft->fresh(), $user, true),
            ]], 202);
        }

        return response()->json(['success' => true, 'data' => $this->payload($result, $user, true)]);
    }

    /** POST /api/admin/content-drafts/{id}/publish — Release: writes the draft into the live module. */
    public function publish(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $data = $request->validate(['comment' => 'nullable|string|max:2000']);
        $draft = $this->workflow->publish(ContentDraft::findOrFail($id), $user, $data['comment'] ?? null);

        return response()->json(['success' => true, 'data' => $this->payload($draft, $user, true)]);
    }

    // ------------------------------------------------------------------------

    protected function payload(ContentDraft $d, User $user, bool $full = false): array
    {
        $d->loadMissing('module:id,training_id,module_index,title');
        $stage = $this->workflow->stage($d);
        $data = [
            'id' => $d->id,
            'kind' => $d->kind,
            'lang' => $d->lang,
            'training_id' => $d->module?->training_id,
            'module' => $d->module ? ['id' => $d->module->id, 'module_index' => $d->module->module_index, 'title' => $d->module->title] : null,
            'status' => $d->status,
            'review_stage' => $stage,
            'review_stage_label' => $stage ? Governance::STAGE_LABELS[$stage] : null,
            'source' => $d->source,
            'ai_generation_run_id' => $d->ai_generation_run_id,
            'published_at' => $d->published_at?->toIso8601String(),
            'updated_at' => $d->updated_at?->toIso8601String(),
            'allowed_actions' => $this->workflow->allowedActions($d, $user),
        ];

        if ($full) {
            $data['payload'] = $d->payload;
            $data['current_live'] = $this->publisher->current($d);
            $data['review_trail'] = ContentReview::where('content_draft_id', $d->id)->with('reviewer:id,name')->orderBy('id')->get()
                ->map(fn (ContentReview $r) => [
                    'id' => $r->id,
                    'action' => $r->action,
                    'stage' => $r->stage,
                    'reviewer' => $r->reviewer ? ['id' => $r->reviewer->id, 'name' => $r->reviewer->name] : null,
                    'comment' => $r->comment,
                    'changes' => $r->changes,
                    'at' => $r->created_at?->toIso8601String(),
                ]);
        } else {
            $data['summary'] = $d->kind === 'knowledge_checks'
                ? count($d->payload['knowledge_checks'] ?? []) . ' knowledge checks'
                : count($d->payload['cards'] ?? []) . ' lesson cards, ' . count($d->payload['objectives'] ?? []) . ' objectives';
        }

        return $data;
    }

    protected function user(Request $request): User
    {
        $user = $request->user();
        if (!$user instanceof User) {
            throw new ModuleCreatorException('forbidden', 'Admin access required.', 403);
        }

        return $user;
    }

    protected function reviewer(Request $request): User
    {
        $user = $this->user($request);
        $any = [Governance::REVIEW_SME, Governance::REVIEW_ECS, Governance::PUBLISH, Governance::AI_GENERATE];
        if (!collect($any)->contains(fn ($p) => Governance::allows($user, $p))) {
            throw ModuleCreatorException::forbidden(Governance::REVIEW_SME);
        }

        return $user;
    }
}
