<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModuleQuizAttemptItem extends Model
{
    protected $fillable = [
        'module_quiz_attempt_id',
        'training_question_id',
        'sort_order',
        'options_mapping',
        'selected_option',
        'is_correct',
    ];

    protected $casts = [
        'options_mapping' => 'array',
        'is_correct' => 'boolean',
    ];

    public function attempt()
    {
        return $this->belongsTo(ModuleQuizAttempt::class, 'module_quiz_attempt_id');
    }

    public function question()
    {
        return $this->belongsTo(TrainingQuestion::class, 'training_question_id');
    }
}
