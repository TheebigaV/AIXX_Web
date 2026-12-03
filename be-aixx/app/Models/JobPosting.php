<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A job opening, posted by an organisation (or admin/import), with the skills it requires. */
class JobPosting extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['closes_at' => 'date:Y-m-d'];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function jobRole()
    {
        return $this->belongsTo(JobRole::class);
    }

    public function skills()
    {
        return $this->belongsToMany(Skill::class, 'job_posting_skills')->withPivot(['required_level', 'importance'])->withTimestamps();
    }

    public function scopeOpen($query)
    {
        return $query->where('status', 'open')->where(fn ($q) => $q->whereNull('closes_at')->orWhere('closes_at', '>=', now()->toDateString()));
    }
}
