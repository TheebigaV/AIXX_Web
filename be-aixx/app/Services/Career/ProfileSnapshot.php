<?php

namespace App\Services\Career;

use App\Models\Student;

/** Compact, AI-safe view of a learner's career profile (no contact details). */
class ProfileSnapshot
{
    public static function for(Student $student): array
    {
        return [
            'headline' => $student->headline,
            'employment_status' => $student->employment_status,
            'education' => $student->educations()->get(['qualification', 'level', 'field_of_study', 'is_current'])->toArray(),
            'experience' => $student->experiences()->get(['title', 'employment_type', 'start_date', 'end_date', 'is_current'])->toArray(),
            'skills' => $student->studentSkills()->get()->map(fn ($s) => ['name' => $s->skill?->name, 'level' => $s->level])->values()->all(),
            'certifications' => $student->certifications()->get(['name', 'issuer', 'verification_status'])->toArray(),
            'goals' => $student->careerGoals()->pluck('title')->all(),
        ];
    }
}
