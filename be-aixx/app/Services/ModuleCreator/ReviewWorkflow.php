<?php

namespace App\Services\ModuleCreator;

use App\Models\AiGenerationRun;
use App\Models\QuestionReview;
use App\Models\TrainingQuestion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Question review workflow:
 *   draft (sme1) -> SME level 1 -> in_review (sme2) -> SME level 2 -> in_review (ecs)
 *   -> ECS -> approved (release) -> content release -> published.
 * A reject at any stage ends the cycle (status rejected). Editing or regenerating content
 * restarts review at SME level 1 so every approval applies to the final wording.
 * Within one review cycle each approval must come from a different person.
 * Published questions are locked; they can only be archived.
 */
class ReviewWorkflow
{
    public const DECISIONS = ['approve', 'reject', 'request_regeneration'];

    /** Actions that start a new review cycle. */
    protected const CYCLE_START = ['generated', 'regenerated', 'edit'];

    protected const NEXT = [
        'sme1' => ['in_review', 'sme2'],
        'sme2' => ['in_review', 'ecs'],
        'ecs' => ['approved', 'release'],
    ];

    public const EDITABLE_FIELDS = ['question', 'options', 'correct_answer', 'explanation', 'option_explanations', 'competency_tag', 'difficulty', 'question_references'];

    public function __construct(protected GenerationRuns $runs)
    {
    }

    /** The stage a question is waiting on (draft questions without a stage start at sme1). */
    public function stage(TrainingQuestion $q): ?string
    {
        return match ($q->status) {
            'draft' => $q->review_stage ?? 'sme1',
            'in_review', 'approved' => $q->review_stage,
            default => null,
        };
    }

    /** What this user may do with the question right now. */
    public function allowedActions(TrainingQuestion $q, User $user): array
    {
        $stage = $this->stage($q);
        $actions = [];
        if ($stage && Governance::allows($user, Governance::STAGES[$stage])) {
            if ($stage !== 'release' && !$this->approvedThisCycle($q, $user)) {
                $actions[] = 'approve';
            }
            $actions[] = 'reject';
        }
        $reviewer = Governance::allows($user, Governance::REVIEW_SME) || Governance::allows($user, Governance::REVIEW_ECS);
        if ($reviewer && !in_array($q->status, ['published', 'archived'], true)) {
            $actions[] = 'edit';
            $actions[] = 'request_regeneration';
        }
        if ($q->status === 'approved' && Governance::allows($user, Governance::PUBLISH)) {
            $actions[] = 'publish';
        }
        if ($q->status === 'published' && Governance::allows($user, Governance::PUBLISH)) {
            $actions[] = 'archive';
        }

        return array_values(array_unique($actions));
    }

    public function review(TrainingQuestion $q, User $user, string $decision, ?string $comment): TrainingQuestion|AiGenerationRun
    {
        if ($decision === 'request_regeneration') {
            return $this->requestRegeneration($q, $user, (string) $comment);
        }

        $stage = $this->stage($q);
        if ($stage === null) {
            throw new ModuleCreatorException('not_in_review', "This question is {$q->status} and is not waiting for review.");
        }
        $permission = Governance::STAGES[$stage];
        if (!Governance::allows($user, $permission)) {
            throw ModuleCreatorException::forbidden($permission);
        }

        if ($decision === 'reject') {
            if (trim((string) $comment) === '') {
                throw new ModuleCreatorException('comment_required', 'Give a reason when rejecting a question.', 422);
            }

            return $this->transition($q, $user, $stage, 'reject', $comment, ['status' => 'rejected', 'review_stage' => null]);
        }

        if ($stage === 'release') {
            throw new ModuleCreatorException('use_publish', 'This question is fully approved. Publish it through content release.');
        }
        if ($this->approvedThisCycle($q, $user)) {
            throw new ModuleCreatorException('independent_review_required', 'You already approved this question at an earlier stage. Each stage needs a different reviewer.');
        }

        [$status, $next] = self::NEXT[$stage];

        return $this->transition($q, $user, $stage, 'approve', $comment, ['status' => $status, 'review_stage' => $next]);
    }

    /** Apply reviewer edits. Any change restarts review at SME level 1. */
    public function edit(TrainingQuestion $q, User $user, array $values, ?string $comment): TrainingQuestion
    {
        if (!Governance::allows($user, Governance::REVIEW_SME) && !Governance::allows($user, Governance::REVIEW_ECS)) {
            throw ModuleCreatorException::forbidden(Governance::REVIEW_SME);
        }
        $this->assertNotLocked($q);

        $changes = collect($values)->only(self::EDITABLE_FIELDS)
            ->filter(fn ($v, $k) => $q->{$k} !== $v)
            ->map(fn ($v, $k) => ['from' => $q->{$k}, 'to' => $v]);
        if ($changes->isEmpty()) {
            return $q;
        }

        return DB::transaction(function () use ($q, $user, $values, $comment, $changes) {
            $stage = $this->stage($q);
            $q->update(collect($values)->only(self::EDITABLE_FIELDS)->all() + ['status' => 'draft', 'review_stage' => 'sme1']);
            QuestionReview::create([
                'training_question_id' => $q->id,
                'stage' => $stage,
                'action' => 'edit',
                'reviewer_id' => $user->id,
                'comment' => $comment,
                'changes' => $changes->all(),
            ]);

            return $q->fresh();
        });
    }

    public function publish(TrainingQuestion $q, User $user, ?string $comment = null): TrainingQuestion
    {
        if (!Governance::allows($user, Governance::PUBLISH)) {
            throw ModuleCreatorException::forbidden(Governance::PUBLISH);
        }
        if ($q->status !== 'approved') {
            throw new ModuleCreatorException('not_approved', 'Only questions approved by both SMEs and the ECS can be published.');
        }

        return $this->transition($q, $user, 'release', 'publish', $comment, ['status' => 'published', 'review_stage' => null]);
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

    protected function requestRegeneration(TrainingQuestion $q, User $user, string $comment): AiGenerationRun
    {
        if (!Governance::allows($user, Governance::REVIEW_SME) && !Governance::allows($user, Governance::REVIEW_ECS)) {
            throw ModuleCreatorException::forbidden(Governance::REVIEW_SME);
        }
        $this->assertNotLocked($q);
        if (trim($comment) === '') {
            throw new ModuleCreatorException('comment_required', 'Tell the AI what to improve when requesting regeneration.', 422);
        }
        $pending = AiGenerationRun::where('training_question_id', $q->id)->whereIn('status', ['queued', 'running'])->exists();
        if ($pending) {
            throw new ModuleCreatorException('regeneration_pending', 'A regeneration for this question is already in progress.');
        }

        // One transaction: a refused run (budget, key, provider) leaves no request behind.
        return DB::transaction(function () use ($q, $user, $comment) {
            QuestionReview::create([
                'training_question_id' => $q->id,
                'stage' => $this->stage($q),
                'action' => 'request_regeneration',
                'reviewer_id' => $user->id,
                'comment' => $comment,
            ]);

            return $this->runs->queue($q->module, $user, AiGenerationRun::KIND_REGENERATION, 1, ['comment' => $comment], null, $q);
        });
    }

    protected function transition(TrainingQuestion $q, User $user, ?string $stage, string $action, ?string $comment, array $values): TrainingQuestion
    {
        return DB::transaction(function () use ($q, $user, $stage, $action, $comment, $values) {
            $q->update($values);
            QuestionReview::create([
                'training_question_id' => $q->id,
                'stage' => $stage,
                'action' => $action,
                'reviewer_id' => $user->id,
                'comment' => $comment,
            ]);

            return $q->fresh();
        });
    }

    /** Whether the user already approved the current content (since the last generate/regenerate/edit). */
    protected function approvedThisCycle(TrainingQuestion $q, User $user): bool
    {
        $cycleStart = QuestionReview::where('training_question_id', $q->id)->whereIn('action', self::CYCLE_START)->max('id') ?? 0;

        return QuestionReview::where('training_question_id', $q->id)
            ->where('id', '>', $cycleStart)
            ->where('action', 'approve')
            ->where('reviewer_id', $user->id)
            ->exists();
    }

    protected function assertNotLocked(TrainingQuestion $q): void
    {
        if (in_array($q->status, ['published', 'archived'], true)) {
            throw new ModuleCreatorException('question_locked', "Published and archived questions cannot be changed here; learner attempts depend on them.");
        }
    }
}
