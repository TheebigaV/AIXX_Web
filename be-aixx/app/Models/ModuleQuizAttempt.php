<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModuleQuizAttempt extends Model
{
    protected $fillable = [
        'student_id',
        'training_module_id',
        'status',
        'total_questions',
        'correct_count',
        'score',
        'passed',
        'pass_mark',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'passed' => 'boolean',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'score' => 'integer',
        'correct_count' => 'integer',
        'total_questions' => 'integer',
        'pass_mark' => 'integer',
    ];

    public function module()
    {
        return $this->belongsTo(TrainingModule::class, 'training_module_id');
    }

    public function items()
    {
        return $this->hasMany(ModuleQuizAttemptItem::class);
    }
}
