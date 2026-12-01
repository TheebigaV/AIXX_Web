<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TrainingQuestion extends Model
{
    public const STATUSES = ['draft', 'in_review', 'approved', 'published', 'rejected', 'archived'];

    public const DIFFICULTIES = ['easy', 'medium', 'hard'];

    public const BANKS = ['module', 'certification'];

    protected $fillable = [
        'training_module_id',
        'bank',
        'question',
        'options',
        'correct_answer',
        'explanation',
        'option_explanations',
        'competency_tag',
        'difficulty',
        'question_references',
        'status',
        'review_stage',
        'source',
        'ai_generation_run_id',
        'version',
        'supersedes_id',
    ];

    protected $casts = [
        'options' => 'array',
        'option_explanations' => 'array',
        'question_references' => 'array',
    ];

    public function module()
    {
        return $this->belongsTo(TrainingModule::class, 'training_module_id');
    }

    public function reviews()
    {
        return $this->hasMany(QuestionReview::class)->orderBy('id');
    }

    public function generationRun()
    {
        return $this->belongsTo(AiGenerationRun::class, 'ai_generation_run_id');
    }

    public function supersedes()
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /** Only published questions are ever served to learners. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published');
    }

    /** Published questions of the module quiz bank (module quizzes, legacy quiz endpoints). */
    public function scopeModuleQuiz(Builder $query): Builder
    {
        return $query->where('status', 'published')->where('bank', 'module');
    }

    /**
     * Learner-facing quality fields, shown only after an answer is graded.
     * $mapping (displayed letter => original letter) re-keys option explanations
     * to the letters the learner saw when options were shuffled.
     */
    public function feedbackFields(?array $mapping = null): array
    {
        $byOriginal = collect($this->option_explanations ?? [])->mapWithKeys(fn ($text, $letter) => [strtoupper($letter) => $text]);
        $optionExplanations = $mapping === null
            ? $byOriginal->sortKeys()->all()
            : collect($mapping)->mapWithKeys(fn ($original, $display) => [$display => $byOriginal->get(strtoupper($original))])
                ->filter(fn ($text) => $text !== null)->sortKeys()->all();

        return [
            'explanation' => $this->explanation,
            'option_explanations' => $optionExplanations ?: null,
            'competency_tag' => $this->competency_tag,
            'difficulty' => $this->difficulty,
            'references' => $this->question_references ?? [],
        ];
    }
}
