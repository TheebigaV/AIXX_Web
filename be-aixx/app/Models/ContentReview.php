<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One step in a content draft's review trail. */
class ContentReview extends Model
{
    protected $fillable = [
        'content_draft_id',
        'stage',
        'action',
        'reviewer_id',
        'comment',
        'changes',
    ];

    protected $casts = [
        'changes' => 'array',
    ];

    public function draft()
    {
        return $this->belongsTo(ContentDraft::class, 'content_draft_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
