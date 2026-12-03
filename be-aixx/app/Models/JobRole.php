<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A target occupation (e.g. "Data Analyst") with the skills it requires. */
class JobRole extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    public function skills()
    {
        return $this->belongsToMany(Skill::class, 'job_role_skills')->withPivot(['required_level', 'importance'])->withTimestamps();
    }
}
