<?php

namespace App\Services\ModuleCreator;

use App\Models\AiGenerationRun;
use App\Models\ContentDraft;
use App\Models\TrainingQuestion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Review workflow shared by questions and content drafts (lesson content, knowledge checks):
 *   draft (sme1) -> SME level 1 -> in_review (sme2) -> SME level 2 -> in_review (ecs)
 *   -> ECS -> approved (release) -> content release -> published.
 * A reject at any stage ends the cycle (status rejected). Editing or regenerating restarts
 * review at SME level 1 so every approval applies to the final wording, and within one
 * cycle each approval must come from a different person.
 *
 * Published questions are locked: a change is made as a new version that goes through the
 * same review and, when released, supersedes (archives) the old one. Learner attempts keep
 * pointing at the version they answered.
 */
class ReviewWorkflow
{
    public const DECISIONS = ['approve', 'reject', 'request_regeneration'];

    /** Actions that start a new review cycle. */
    protected const CYCLE_START = ['generated', 'regenerated', 'edit', 'new_version'];

    protected const NEXT = [
        'sme1' => ['in_review', 'sme2'],
        'sme2' => ['in_review', 'ecs'],
        'ecs' => ['approved', 'release'],
    ];

    public const EDITABLE_FIELDS = ['question', 'options', 'correct_answer', 'explanation', 'option_explanations', 'competency_tag', 'difficulty', 'question_references'];

    public function __construct(protected GenerationRuns $runs, protected ContentPublisher $publisher)
    {
    }

    /** The stage an item is waiting on (drafts without a stage start at sme1). */
    public function stage(Model $item): ?string
    {
        return match ($item->status) {
            'draft' => $item->review_stage ?? 'sme1',
            'in_review', 'approved' => $item->review_stage,
            default => null,
        };
    }

    /** What this user may do with the item right now. */
    public function allowedActions(Model $item, User $user): array
    {
        $stage = $this->stage($item);
        $actions = [];
        if ($stage && Governance::allows($user, Governance::STAGES[$stage])) {
            if ($stage !== 'release' && !$this->approvedThisCycle($item, $user)) {
                $actions[] = 'approve';
            }
            $actions[] = 'reject';
        }
        if ($this->isReviewer($user) && !$this->isLocked($item)) {
            $actions[] = 'edit';
            $actions[] = 'request_regeneration';
        }
        $publisher = Governance::allows($user, Governance::PUBLISH);
        if ($item->status === 'approved' && $publisher) {
            $actions[] = 'publish';
        }
        if ($item instanceof TrainingQuestion && $item->status === 'published') {
            if ($this->isReviewer($user) && !$this->openVersion($item)) {
                $actions[] = 'new_version';
            }
            if ($publisher) {
                $actions[] = 'archive';
            }
        }

        return array_values(array_unique($actions));
    }

    public function review(Model $item, User $user, string $decision, ?string $comment): Model|AiGenerationRun
    {
        if ($decision === 'request_regeneration') {
            return $this->requestRegeneration($item, $user, (string) $comment);
        }

        $stage = $this->stage($item);
        if ($stage === null) {
            throw new ModuleCreatorException('not_in_review', "This item is {$item->status} and is not waiting for review.");
        }
        $permission = Governance::STAGES[$stage];
        if (!Governance::allows($user, $permission)) {
            throw ModuleCreatorException::forbidden($permission);
        }

        if ($decision === 'reject') {
            if (trim((string) $comment) === '') {
                throw new ModuleCreatorException('comment_required', 'Give a reason when rejecting.', 422);
            }

            return $this->transition($item, $user, $stage, 'reject', $comment, ['status' => 'rejected', 'review_stage' => null]);
        }

        if ($stage === 'release') {
            throw new ModuleCreatorException('use_publish', 'This item is fully approved. Publish it through content release.');
        }
        if ($this->approvedThisCycle($item, $user)) {
            throw new ModuleCreatorException('independent_review_required', 'You already approved this at an earlier stage. Each stage needs a different reviewer.');
        }

        [$status, $next] = self::NEXT[$stage];

        return $this->transition($item, $user, $stage, 'approve', $comment, ['status' => $status, 'review_stage' => $next]);
    }

    /** Apply reviewer edits (question fields, or a content draft's payload). Any change restarts review at SME level 1. */
    public function edit(Model $item, User $user, array $values, ?string $comment): Model
    {
        if (!$this->isReviewer($user)) {
            throw ModuleCreatorException::forbidden(Governance::REVIEW_SME);
        }
        if ($this->isLocked($item)) {
            throw new ModuleCreatorException('question_locked', $item instanceof TrainingQuestion
                ? 'Published questions cannot be edited in place; create a new version instead.'
                : 'Published content drafts cannot be changed; generate or create a new draft.');
        }

        $fields = $item instanceof ContentDraft ? ['payload'] : self::EDITABLE_FIELDS;
        $changes = collect($values)->only($fields)
            ->filter(fn ($v, $k) => $item->{$k} !== $v)
            ->map(fn ($v, $k) => ['from' => $item->{$k}, 'to' => $v]);
        if ($changes->isEmpty()) {
            return $item;
        }

        return DB::transaction(function () use ($item, $user, $values, $comment, $changes, $fields) {
            $stage = $this->stage($item);
            $item->update(collect($values)->only($fields)->all() + ['status' => 'draft', 'review_stage' => 'sme1']);
            $item->reviews()->create([
                'stage' => $stage,
                'action' => 'edit',
                'reviewer_id' => $user->id,
                'comment' => $comment,
                'changes' => $changes->all(),
            ]);

            return $item->fresh();
        });
    }

    /**
     * Start a new version of a published question: a draft copy (with any edits applied) that goes
     * through full review. The published version stays live until the new one is released.
     */
    public function newVersion(TrainingQuestion $q, User $user, array $values, ?string $comment): TrainingQuestion
    {
        if (!$this->isReviewer($user)) {
            throw ModuleCreatorException::forbidden(Governance::REVIEW_SME);
        }
        if ($q->status !== 'published') {
            throw new ModuleCreatorException('not_published', 'Only published questions get new versions; edit drafts directly.');
        }
        if ($open = $this->openVersion($q)) {
            throw new ModuleCreatorException('version_in_progress', "Version {$open->version} of this question is already in review.", 409, ['version_id' => $open->id]);
        }

        return DB::transaction(function () use ($q, $user, $values, $comment) {
            $base = $q->only(array_merge(self::EDITABLE_FIELDS, ['training_module_id', 'bank', 'source', 'ai_generation_run_id']));
            $edits = collect($values)->only(self::EDITABLE_FIELDS)->all();
            $copy = TrainingQuestion::create(array_merge($base, $edits, [
                'status' => 'draft',
                'review_stage' => 'sme1',
                'version' => $q->version + 1,
                'supersedes_id' => $q->id,
            ]));
            $copy->reviews()->create([
                'stage' => null,
                'action' => 'new_version',
                'reviewer_id' => $user->id,
                'comment' => $comment ?: "Version {$copy->version} of question #{$q->id}.",
                'changes' => collect($edits)->filter(fn ($v, $k) => $q->{$k} !== $v)->map(fn ($v, $k) => ['from' => $q->{$k}, 'to' => $v])->all() ?: null,
            ]);

            return $copy;
        });
    }

    public function publish(Model $item, User $user, ?string $comment = null): Model
    {
        if (!Governance::allows($user, Governance::PUBLISH)) {
            throw ModuleCreatorException::forbidden(Governance::PUBLISH);
        }
        if ($item->status !== 'approved') {
            throw new ModuleCreatorException('not_approved', 'Only items approved by both SMEs and the ECS can be published.');
        }

        return DB::transaction(function () use ($item, $user, $comment) {
            if ($item instanceof ContentDraft) {
                $this->publisher->apply($item);
                $item->published_at = now();
            }
            $published = $this->transition($item, $user, 'release', 'publish', $comment, ['status' => 'published', 'review_stage' => null]);

            if ($item instanceof TrainingQuestion && $item->supersedes_id) {
                $old = TrainingQuestion::find($item->supersedes_id);
                if ($old && $old->status === 'published') {
                    $this->transition($old, $user, null, 'superseded', "Replaced by version {$item->version} (question #{$item->id}).", ['status' => 'archived', 'review_stage' => null]);
                }
            }

            return $published;
        });
    }

    public function archive(TrainingQuestion $q, User $user, ?string $comment): TrainingQuestion
    {
        if (!Governance::allows($user, Governance::PUBLISH)) {
            throw ModuleCreatorException::forbidden(Governance::PUBLISH);
        }
        if ($q->status !== 'published') {
            throw new ModuleCreatorException('not_published', 'Only published questions can be archived.');
        }

        return $this->transition($q, $user, null, 'archive', $comment, ['status' => 'archived', 'review_stage' => null]);
    }

    /** The draft version of a published question still in review, if any. */
    public function openVersion(TrainingQuestion $q): ?TrainingQuestion
    {
        return TrainingQuestion::where('supersedes_id', $q->id)->whereIn('status', ['draft', 'in_review', 'approved'])->first();
    }

    protected function requestRegeneration(Model $item, User $user, string $comment): AiGenerationRun
    {
        if (!$this->isReviewer($user)) {
            throw ModuleCreatorException::forbidden(Governance::REVIEW_SME);
        }
        if ($this->isLocked($item)) {
            throw new ModuleCreatorException('question_locked', 'Published items cannot be regenerated.');
        }
        if (trim($comment) === '') {
            throw new ModuleCreatorException('comment_required', 'Tell the AI what to improve when requesting regeneration.', 422);
        }
        $column = $item instanceof ContentDraft ? 'content_draft_id' : 'training_question_id';
        if (AiGenerationRun::where($column, $item->id)->whereIn('status', ['queued', 'running'])->exists()) {
            throw new ModuleCreatorException('regeneration_pending', 'A regeneration for this item is already in progress.');
        }

        // One transaction: a refused run (budget, key, provider) leaves no request behind.
        return DB::transaction(function () use ($item, $user, $comment) {
            $item->reviews()->create([
                'stage' => $this->stage($item),
                'action' => 'request_regeneration',
                'reviewer_id' => $user->id,
                'comment' => $comment,
            ]);

            return $item instanceof ContentDraft
                ? $this->runs->queue($item->module, $user, AiGenerationRun::KIND_CONTENT_REGENERATION, 1, ['comment' => $comment, 'lang' => $item->lang], null, null, $item)
                : $this->runs->queue($item->module, $user, AiGenerationRun::KIND_REGENERATION, 1, ['comment' => $comment], null, $item);
        });
    }

    protected function transition(Model $item, User $user, ?string $stage, string $action, ?string $comment, array $values): Model
    {
        return DB::transaction(function () use ($item, $user, $stage, $action, $comment, $values) {
            $item->fill($values)->save();
            $item->reviews()->create([
                'stage' => $stage,
                'action' => $action,
                'reviewer_id' => $user->id,
                'comment' => $comment,
            ]);

            return $item->fresh();
        });
    }

    /** Whether the user already approved the current content (since the last generate/regenerate/edit/new version). */
    protected function approvedThisCycle(Model $item, User $user): bool
    {
        $cycleStart = $item->reviews()->reorder()->whereIn('action', self::CYCLE_START)->max('id') ?? 0;

        return $item->reviews()->reorder()
            ->where('id', '>', $cycleStart)
            ->where('action', 'approve')
            ->where('reviewer_id', $user->id)
            ->exists();
    }

    protected function isReviewer(User $user): bool
    {
        return Governance::allows($user, Governance::REVIEW_SME) || Governance::allows($user, Governance::REVIEW_ECS);
    }

    protected function isLocked(Model $item): bool
    {
        return in_array($item->status, ['published', 'archived'], true);
    }
}
