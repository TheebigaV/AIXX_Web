<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CareerRoadmapItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['target_date' => 'date:Y-m-d', 'completed_at' => 'datetime'];

    public function roadmap()
    {
        return $this->belongsTo(CareerRoadmap::class, 'career_roadmap_id');
    }

    public function skill()
    {
        return $this->belongsTo(Skill::class);
    }

    public function training()
    {
        return $this->belongsTo(Training::class);
    }

    public function institutionCourse()
    {
        return $this->belongsTo(InstitutionCourse::class);
    }
}
