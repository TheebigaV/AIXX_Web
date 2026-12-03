<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audit record of one AI generation call: who asked, which provider/model, tokens, cost and outcome. */
class AiGenerationRun extends Model
{
    public const KIND_MODULE_MCQS = 'module_mcqs';
    public const KIND_REGENERATION = 'question_regeneration';
    public const KIND_LESSON = 'lesson_content';
    public const KIND_KNOWLEDGE_CHECKS = 'knowledge_checks';
    public const KIND_CONTENT_REGENERATION = 'content_regeneration';

    public const CONTENT_KINDS = [self::KIND_LESSON, self::KIND_KNOWLEDGE_CHECKS, self::KIND_CONTENT_REGENERATION];

    protected $fillable = [
        'kind',
        'training_id',
        'training_module_id',
        'training_question_id',
        'content_draft_id',
        'ai_provider_id',
        'provider',
        'model',
        'prompt_version',
        'status',
        'requested_count',
        'created_count',
        'rejected_count',
        'options',
        'rejected_items',
        'input_tokens',
        'output_tokens',
        'cost_usd',
        'error',
        'requested_by',
        'student_id',
        'tenant_id',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'options' => 'array',
        'rejected_items' => 'array',
        'cost_usd' => 'float',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'requested_count' => 'integer',
        'created_count' => 'integer',
        'rejected_count' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function training()
    {
        return $this->belongsTo(Training::class);
    }

    public function module()
    {
        return $this->belongsTo(TrainingModule::class, 'training_module_id');
    }

    public function aiProvider()
    {
        return $this->belongsTo(AiProvider::class);
    }

    public function contentDrafts()
    {
        return $this->hasMany(ContentDraft::class);
    }

    public function questions()
    {
        return $this->hasMany(TrainingQuestion::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
