<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A personalised career development roadmap built from a skill-gap analysis. */
class CareerRoadmap extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['target_date' => 'date:Y-m-d'];

    public function items()
    {
        return $this->hasMany(CareerRoadmapItem::class)->orderBy('sort_order');
    }

    public function analysis()
    {
        return $this->belongsTo(SkillGapAnalysis::class, 'skill_gap_analysis_id');
    }
}
