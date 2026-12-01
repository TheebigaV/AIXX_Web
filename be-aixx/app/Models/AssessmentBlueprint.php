<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssessmentBlueprint extends Model
{
    protected $fillable = [
        'training_id',
        'total_questions',
        'pass_mark',
        'max_attempts',
        'question_source',
        'group_by',
        'topics',
    ];

    protected $casts = [
        'topics' => 'array',
        'total_questions' => 'integer',
        'pass_mark' => 'integer',
        'max_attempts' => 'integer',
    ];

    /** Bank the exam draws from: the module quiz bank or the separate certification bank. */
    public function bank(): string
    {
        return $this->question_source === 'certification_bank' ? 'certification' : 'module';
    }

    public function groupsByCompetency(): bool
    {
        return $this->group_by === 'competency';
    }

    /** A topic's grouping key: its competency tag, or its module index. */
    public function topicKey(array $topic): string|int|null
    {
        return $this->groupsByCompetency() ? ($topic['competency_tag'] ?? null) : ($topic['module_index'] ?? null);
    }

    /** The grouping key of a question (module relation loaded). */
    public function questionKey(TrainingQuestion $question): string|int|null
    {
        return $this->groupsByCompetency() ? $question->competency_tag : $question->module?->module_index;
    }

    public function topicFor(string|int|null $key): ?array
    {
        return collect($this->topics ?? [])->first(fn ($t) => $this->topicKey($t) === $key);
    }

    public function training()
    {
        return $this->belongsTo(Training::class);
    }
}
