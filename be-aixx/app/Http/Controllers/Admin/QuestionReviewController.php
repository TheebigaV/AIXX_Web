<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGenerationRun;
use App\Models\QuestionReview;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use App\Models\User;
use App\Services\ModuleCreator\Governance;
use App\Services\ModuleCreator\ModuleCreatorException;
use App\Services\ModuleCreator\ReviewWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Question review queue for SMEs (two independent levels), the EduTech Curriculum
 * Specialist and content release. Every action is recorded in question_reviews.
 */
class QuestionReviewController extends Controller
{
    public function __construct(protected ReviewWorkflow $workflow)
    {
    }

    /**
     * GET /api/admin/question-review?training_id=&module_id=&status=&stage=&source=&run_id=&mine=1
     * Defaults to questions still in review (draft, in_review, approved). mine=1: only those the user can act on.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $statuses = $request->filled('status') ? explode(',', (string) $request->query('status')) : ['draft', 'in_review', 'approved'];

        $query = TrainingQuestion::query()
            ->with(['module:id,training_id,module_index,title'])
            ->whereIn('status', $statuses)
            ->when($request->filled('training_id'), fn ($q) => $q->whereHas('module', fn ($m) => $m->where('training_id', $request->integer('training_id'))))
            ->when($request->filled('module_id'), fn ($q) => $q->where('training_module_id', $request->integer('module_id')))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->query('source')))
            ->when($request->filled('bank'), fn ($q) => $q->where('bank', $request->query('bank')))
            ->when($request->filled('run_id'), fn ($q) => $q->where('ai_generation_run_id', $request->integer('run_id')))
            ->when($request->filled('stage'), fn ($q) => $request->query('stage') === 'sme1'
                ? $q->where(fn ($w) => $w->where('review_stage', 'sme1')->orWhere(fn ($d) => $d->where('status', 'draft')->whereNull('review_stage')))
                : $q->where('review_stage', $request->query('stage')))
            ->when($request->boolean('mine'), fn ($q) => $q->where(function ($w) use ($user) {
                $stages = collect(Governance::STAGES)->filter(fn ($perm) => Governance::allows($user, $perm))->keys();
                $w->whereIn('review_stage', $stages);
                if ($stages->contains('sme1')) {
                    $w->orWhere(fn ($d) => $d->where('status', 'draft')->whereNull('review_stage'));
                }
            }))
            ->orderBy('training_module_id')->orderBy('id');

        $page = $query->paginate((int) $request->get('per_page', 20));
        $page->setCollection($page->getCollection()->map(fn (TrainingQuestion $q) => $this->payload($q, $user)));

        return response()->json(['success' => true, 'data' => $page]);
    }

    /** GET /api/admin/training-questions/{id} — Full question, review trail and allowed actions. */
    public function show(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $q = TrainingQuestion::with('module:id,training_id,module_index,title')->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->payload($q, $user, true)]);
    }

    /** PUT /api/admin/training-questions/{id} — Reviewer edit; restarts review at SME level 1. */
    public function update(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $q = TrainingQuestion::findOrFail($id);
        [$values, $comment] = $this->editValues($request, $q);
        $q = $this->workflow->edit($q, $user, $values, $comment);

        return response()->json(['success' => true, 'data' => $this->payload($q, $user, true)]);
    }

    /**
     * POST /api/admin/training-questions/{id}/new-version — Change a published question: creates a draft
     * version (same body as PUT, all fields optional) that goes through full review and replaces the
     * published one when released. The published version stays live meanwhile.
     */
    public function newVersion(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $q = TrainingQuestion::findOrFail($id);
        [$values, $comment] = $this->editValues($request, $q);
        $copy = $this->workflow->newVersion($q, $user, $values, $comment);

        return response()->json(['success' => true, 'data' => $this->payload($copy, $user, true)], 201);
    }

    /** @return array{0: array, 1: ?string} validated question values and the reviewer comment */
    protected function editValues(Request $request, TrainingQuestion $q): array
    {
        $optionCount = count($request->input('options', $q->options ?? []));
        $letters = array_slice(['A', 'B', 'C', 'D', 'E', 'F'], 0, max(2, $optionCount));

        $data = $request->validate([
            'question' => 'sometimes|string|min:10|max:2000',
            'options' => 'sometimes|array|min:2|max:6',
            'options.*' => 'required|string|max:500',
            'correct_answer' => ['sometimes', 'string', Rule::in($letters)],
            'explanation' => 'sometimes|nullable|string|max:2000',
            'option_explanations' => 'sometimes|nullable|array',
            'option_explanations.*' => 'nullable|string|max:2000',
            'competency_tag' => 'sometimes|nullable|string|max:255',
            'difficulty' => ['sometimes', 'nullable', Rule::in(TrainingQuestion::DIFFICULTIES)],
            'references' => 'sometimes|nullable|array',
            'references.*.title' => 'required|string|max:255',
            'references.*.section' => 'nullable|string|max:255',
            'references.*.url' => 'nullable|url|max:500',
            'comment' => 'nullable|string|max:2000',
        ]);
        if (isset($data['option_explanations']) && array_diff(array_keys($data['option_explanations']), $letters)) {
            throw new ModuleCreatorException('invalid_option_explanations', 'option_explanations keys must be option letters (' . implode(', ', $letters) . ').', 422);
        }
        if (!isset($data['correct_answer']) && isset($data['options']) && !in_array($q->correct_answer, $letters, true)) {
            throw new ModuleCreatorException('correct_answer_required', 'The current correct_answer no longer points to an option; send correct_answer too.', 422);
        }

        $values = collect($data)->except(['comment', 'references'])->all();
        if (isset($values['options'])) {
            $values['options'] = array_values($values['options']);
        }
        if (array_key_exists('references', $data)) {
            $values['question_references'] = $data['references'] === null ? null
                : collect($data['references'])->map(fn ($r) => array_filter(['title' => $r['title'], 'section' => $r['section'] ?? null, 'url' => $r['url'] ?? null]))->values()->all();
        }

        return [$values, $data['comment'] ?? null];
    }

    /**
     * POST /api/admin/training-questions/{id}/review — {decision: approve|reject|request_regeneration, comment}.
     * request_regeneration queues an AI rewrite (202) using the comment as guidance.
     */
    public function review(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $data = $request->validate([
            'decision' => ['required', Rule::in(ReviewWorkflow::DECISIONS)],
            'comment' => 'nullable|string|max:2000',
        ]);
        $q = TrainingQuestion::findOrFail($id);
        $result = $this->workflow->review($q, $user, $data['decision'], $data['comment'] ?? null);

        if ($result instanceof AiGenerationRun) {
            $result = $result->fresh();
            return response()->json(['success' => true, 'data' => [
                'regeneration_run' => ['id' => $result->id, 'status' => $result->status, 'error' => $result->error],
                'question' => $this->payload($q->fresh(), $user, true),
            ]], 202);
        }

        return response()->json(['success' => true, 'data' => $this->payload($result, $user, true)]);
    }

    /** POST /api/admin/question-review/bulk — {question_ids: [...], decision: approve|reject, comment}. Results per question. */
    public function bulk(Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $data = $request->validate([
            'question_ids' => 'required|array|min:1|max:100',
            'question_ids.*' => 'integer|distinct',
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'comment' => 'nullable|string|max:2000',
        ]);

        $questions = TrainingQuestion::whereIn('id', $data['question_ids'])->get()->keyBy('id');
        $results = collect($data['question_ids'])->map(function ($id) use ($questions, $user, $data) {
            $q = $questions->get($id);
            if (!$q) {
                return ['id' => $id, 'ok' => false, 'code' => 'not_found', 'message' => 'Question not found.'];
            }
            try {
                $q = $this->workflow->review($q, $user, $data['decision'], $data['comment'] ?? null);
                return ['id' => $id, 'ok' => true, 'status' => $q->status, 'review_stage' => $q->review_stage];
            } catch (ModuleCreatorException $e) {
                return ['id' => $id, 'ok' => false, 'code' => $e->errorCode, 'message' => $e->getMessage()];
            }
        });

        return response()->json(['success' => true, 'data' => [
            'processed' => $results->where('ok', true)->count(),
            'failed' => $results->where('ok', false)->count(),
            'results' => $results->values(),
        ]]);
    }

    /** POST /api/admin/training-questions/{id}/publish — Content release of an ECS-approved question. */
    public function publish(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $data = $request->validate(['comment' => 'nullable|string|max:2000']);
        $q = $this->workflow->publish(TrainingQuestion::findOrFail($id), $user, $data['comment'] ?? null);

        return response()->json(['success' => true, 'data' => $this->payload($q, $user, true)]);
    }

    /** POST /api/admin/training-questions/{id}/archive — Withdraw a published question from learners. */
    public function archive(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        $data = $request->validate(['comment' => 'required|string|max:2000']);
        $q = $this->workflow->archive(TrainingQuestion::findOrFail($id), $user, $data['comment']);

        return response()->json(['success' => true, 'data' => $this->payload($q, $user, true)]);
    }

    /** POST /api/admin/training-modules/{id}/publish-approved — Release every approved question of a module. */
    public function publishApproved(int $id, Request $request): JsonResponse
    {
        $user = $this->reviewer($request);
        if (!Governance::allows($user, Governance::PUBLISH)) {
            throw ModuleCreatorException::forbidden(Governance::PUBLISH);
        }
        $data = $request->validate(['comment' => 'nullable|string|max:2000']);
        $module = TrainingModule::findOrFail($id);

        $published = TrainingQuestion::where('training_module_id', $module->id)->where('status', 'approved')->get()
            ->map(fn ($q) => $this->workflow->publish($q, $user, $data['comment'] ?? null)->id);

        return response()->json(['success' => true, 'data' => [
            'module_id' => $module->id,
            'published_count' => $published->count(),
            'published_ids' => $published->values(),
            'published_bank_size' => TrainingQuestion::moduleQuiz()->where('training_module_id', $module->id)->count(),
            'published_certification_bank_size' => TrainingQuestion::published()->where('bank', 'certification')->where('training_module_id', $module->id)->count(),
        ]]);
    }

    // ------------------------------------------------------------------------

    protected function payload(TrainingQuestion $q, User $user, bool $withTrail = false): array
    {
        $q->loadMissing('module:id,training_id,module_index,title');
        $stage = $this->workflow->stage($q);
        $letters = array_slice(['A', 'B', 'C', 'D', 'E', 'F'], 0, count($q->options ?? []));

        $data = [
            'id' => $q->id,
            'training_id' => $q->module?->training_id,
            'module' => $q->module ? ['id' => $q->module->id, 'module_index' => $q->module->module_index, 'title' => $q->module->title] : null,
            'bank' => $q->bank,
            'version' => $q->version,
            'supersedes_id' => $q->supersedes_id,
            'open_version_id' => $q->status === 'published' ? $this->workflow->openVersion($q)?->id : null,
            'question' => $q->question,
            'options' => $letters ? array_combine($letters, array_values($q->options)) : [],
            'correct_answer' => $q->correct_answer,
            'explanation' => $q->explanation,
            'option_explanations' => $q->option_explanations,
            'competency_tag' => $q->competency_tag,
            'difficulty' => $q->difficulty,
            'references' => $q->question_references ?? [],
            'status' => $q->status,
            'review_stage' => $stage,
            'review_stage_label' => $stage ? Governance::STAGE_LABELS[$stage] : null,
            'source' => $q->source,
            'ai_generation_run_id' => $q->ai_generation_run_id,
            'updated_at' => $q->updated_at?->toIso8601String(),
            'allowed_actions' => $this->workflow->allowedActions($q, $user),
        ];

        if ($withTrail) {
            $data['history'] = TrainingQuestion::where(fn ($w) => $w->where('id', $q->supersedes_id)->orWhere('supersedes_id', $q->id))
                ->get(['id', 'version', 'status'])->values();
            $data['review_trail'] = QuestionReview::where('training_question_id', $q->id)->with('reviewer:id,name')->orderBy('id')->get()
                ->map(fn (QuestionReview $r) => [
                    'id' => $r->id,
                    'action' => $r->action,
                    'stage' => $r->stage,
                    'reviewer' => $r->reviewer ? ['id' => $r->reviewer->id, 'name' => $r->reviewer->name] : null,
                    'comment' => $r->comment,
                    'changes' => $r->changes,
                    'at' => $r->created_at?->toIso8601String(),
                ]);
        }

        return $data;
    }

    /** Anyone with a review, release or generation permission may open the queue. */
    protected function reviewer(Request $request): User
    {
        $user = $request->user();
        if (!$user instanceof User) {
            throw new ModuleCreatorException('forbidden', 'Admin access required.', 403);
        }
        $any = [Governance::REVIEW_SME, Governance::REVIEW_ECS, Governance::PUBLISH, Governance::AI_GENERATE];
        if (!collect($any)->contains(fn ($p) => Governance::allows($user, $p))) {
            throw ModuleCreatorException::forbidden(Governance::REVIEW_SME);
        }

        return $user;
    }
}
