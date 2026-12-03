<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A course/qualification offered by an institution, with fees, duration, delivery and entry requirements. */
class InstitutionCourse extends Model
{
    protected $guarded = ['id', 'institution_id'];

    protected $casts = ['intake_dates' => 'array', 'fees' => 'float', 'duration_months' => 'integer'];

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    public function skills()
    {
        return $this->belongsToMany(Skill::class, 'institution_course_skills')->withPivot('level')->withTimestamps();
    }

    public function applications()
    {
        return $this->hasMany(CourseApplication::class);
    }

    /** Published courses of approved institutions. */
    public function scopePubliclyVisible($query)
    {
        return $query->where('status', 'published')->whereHas('institution', fn ($q) => $q->where('status', 'approved'));
    }

    public function summary(): array
    {
        $this->loadMissing('institution');

        return [
            'id' => $this->id,
            'title' => $this->title,
            'qualification_name' => $this->qualification_name,
            'level' => $this->level,
            'fees' => $this->fees,
            'currency' => $this->currency,
            'duration_text' => $this->duration_text,
            'duration_months' => $this->duration_months,
            'delivery_mode' => $this->delivery_mode,
            'city' => $this->city ?? $this->institution?->city,
            'institution' => $this->institution?->present(),
        ];
    }

    public function detail(): array
    {
        $this->loadMissing('skills');

        return $this->summary() + [
            'awarding_body' => $this->awarding_body,
            'description' => $this->description,
            'entry_requirements' => $this->entry_requirements,
            'intake_dates' => $this->intake_dates ?? [],
            'application_url' => $this->application_url,
            'status' => $this->status,
            'skills' => $this->skills->map(fn (Skill $s) => $s->present() + ['level' => (int) $s->pivot->level])->values(),
        ];
    }
}
