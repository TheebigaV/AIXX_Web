<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SkillGapAnalysis extends Model
{
    protected $table = 'skill_gap_analyses';

    protected $guarded = ['id'];

    protected $casts = ['matched' => 'array', 'gaps' => 'array', 'ai_recommendations' => 'array', 'match_score' => 'integer'];

    public function jobRole()
    {
        return $this->belongsTo(JobRole::class);
    }

    public function jobPosting()
    {
        return $this->belongsTo(JobPosting::class);
    }
}
