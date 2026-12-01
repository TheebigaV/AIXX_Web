<?php

namespace App\Services\ModuleCreator;

use App\Models\CertificationAttemptItem;
use App\Models\ModuleQuizAttemptItem;
use App\Models\QuestionReview;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use Illuminate\Support\Facades\DB;

/**
 * Saves the module editor's question list without destroying history. The editor used to
 * delete and recreate every question, which also deleted learners' attempt answers and the
 * review trail. Now, per module-bank question:
 *  - unchanged: kept as is;
 *  - changed: updated in place, or (if learners have answered it) replaced by a new published
 *    version that supersedes and archives the old one;
 *  - missing from the list: deleted, or archived if learners have answered it.
 * Questions under governed review (drafts, in review, approved, rejected, archived) and
 * questions released through the review workflow are never changed here; they are reported
 * as skipped and must be changed through the review screens.
 */
class LegacyQuestionSync
{
    protected const FIELDS = ['question', 'options', 'correct_answer', 'explanation'];

    /** @return array{created:int, updated:int, versioned:int, deleted:int, archived:int, skipped:array<int>} */
    public function sync(TrainingModule $module, array $submitted): array
    {
        $result = ['created' => 0, 'updated' => 0, 'versioned' => 0, 'deleted' => 0, 'archived' => 0, 'skipped' => []];

        DB::transaction(function () use ($module, $submitted, &$result) {
            $existing = $module->questions()->where('bank', 'module')->get()->keyBy('id');
            $seen = [];

            foreach ($submitted as $row) {
                $values = $this->values($row);
                $id = isset($row['id']) ? (int) $row['id'] : null;
                $q = $id ? $existing->get($id) : null;

                if (!$q) {
                    if ($values['question'] !== '') {
                        $module->questions()->create($values + ['bank' => 'module', 'status' => 'published', 'source' => 'manual']);
                        $result['created']++;
                    }
                    continue;
                }

                $seen[$q->id] = true;
                if (!$this->changed($q, $values)) {
                    continue;
                }
                if ($this->governed($q)) {
                    $result['skipped'][] = $q->id;
                    continue;
                }
                if ($this->hasHistory($q)) {
                    $copy = TrainingQuestion::create(array_merge(
                        $q->only(['training_module_id', 'bank', 'option_explanations', 'competency_tag', 'difficulty', 'question_references', 'source']),
                        $values,
                        ['status' => 'published', 'version' => $q->version + 1, 'supersedes_id' => $q->id]
                    ));
                    $q->update(['status' => 'archived', 'review_stage' => null]);
                    QuestionReview::create(['training_question_id' => $q->id, 'action' => 'superseded', 'comment' => "Replaced by version {$copy->version} (question #{$copy->id}) from the module editor."]);
                    $result['versioned']++;
                } else {
                    $q->update($values);
                    $result['updated']++;
                }
            }

            foreach ($existing->reject(fn ($q) => isset($seen[$q->id])) as $q) {
                if ($this->governed($q)) {
                    continue; // not shown as editable in the module editor, so its absence is not a removal
                }
                if ($this->hasHistory($q)) {
                    $q->update(['status' => 'archived', 'review_stage' => null]);
                    QuestionReview::create(['training_question_id' => $q->id, 'action' => 'archive', 'comment' => 'Removed in the module editor.']);
                    $result['archived']++;
                } else {
                    $q->delete();
                    $result['deleted']++;
                }
            }
        });

        return $result;
    }

    /** Options may arrive as a list or as {"A": ..., "B": ...}; stored as a list in letter order. */
    protected function values(array $row): array
    {
        $options = $row['options'] ?? [];
        if (is_array($options) && !array_is_list($options)) {
            $options = collect(['A', 'B', 'C', 'D', 'E', 'F'])->map(fn ($l) => $options[$l] ?? null)->filter(fn ($o) => $o !== null && $o !== '')->values()->all();
        }

        return [
            'question' => trim((string) ($row['question'] ?? '')),
            'options' => array_values((array) $options),
            'correct_answer' => strtoupper(trim((string) ($row['correct_answer'] ?? 'A'))),
            'explanation' => isset($row['explanation']) && trim((string) $row['explanation']) !== '' ? trim((string) $row['explanation']) : null,
        ];
    }

    protected function changed(TrainingQuestion $q, array $values): bool
    {
        return collect(self::FIELDS)->contains(fn ($f) => $q->{$f} !== $values[$f]);
    }

    /** In the review workflow, or released through it: only the review screens may change it. */
    protected function governed(TrainingQuestion $q): bool
    {
        return $q->status !== 'published' || $q->source === 'ai' || $q->reviews()->exists();
    }

    protected function hasHistory(TrainingQuestion $q): bool
    {
        return CertificationAttemptItem::where('training_question_id', $q->id)->exists()
            || ModuleQuizAttemptItem::where('training_question_id', $q->id)->exists();
    }
}
