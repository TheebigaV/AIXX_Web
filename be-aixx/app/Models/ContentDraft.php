<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** AI-drafted lesson content or knowledge checks for one module and language, reviewed before release. */
class ContentDraft extends Model
{
    public const KINDS = ['lesson', 'knowledge_checks'];

    protected $fillable = [
        'training_module_id',
        'lang',
        'kind',
        'payload',
        'status',
        'review_stage',
        'source',
        'ai_generation_run_id',
        'published_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'published_at' => 'datetime',
    ];

    public function module()
    {
        return $this->belongsTo(TrainingModule::class, 'training_module_id');
    }

    public function reviews()
    {
        return $this->hasMany(ContentReview::class)->orderBy('id');
    }

    public function generationRun()
    {
        return $this->belongsTo(AiGenerationRun::class, 'ai_generation_run_id');
    }
}
