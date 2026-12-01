<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One step in a question's review trail (approve, reject, edit, regenerate, publish, ...). */
class QuestionReview extends Model
{
    protected $fillable = [
        'training_question_id',
        'stage',
        'action',
        'reviewer_id',
        'comment',
        'changes',
    ];

    protected $casts = [
        'changes' => 'array',
    ];

    public function question()
    {
        return $this->belongsTo(TrainingQuestion::class, 'training_question_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
