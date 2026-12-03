<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A learner's application to an institution course, tracked through to completion. */
class CourseApplication extends Model
{
    public const OPEN = ['submitted', 'under_review', 'accepted', 'enrolled'];

    protected $guarded = ['id'];

    protected $casts = ['decided_at' => 'datetime', 'enrolled_at' => 'datetime', 'completed_at' => 'datetime'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function course()
    {
        return $this->belongsTo(InstitutionCourse::class, 'institution_course_id');
    }

    public function certification()
    {
        return $this->hasOne(StudentCertification::class);
    }

    public function present(bool $forInstitution = false): array
    {
        $this->loadMissing('course.institution');
        $data = [
            'id' => $this->id,
            'status' => $this->status,
            'message' => $this->message,
            'preferred_intake' => $this->preferred_intake,
            'institution_note' => $this->institution_note,
            'course' => $this->course?->summary(),
            'applied_at' => $this->created_at?->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'enrolled_at' => $this->enrolled_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
        if ($forInstitution) {
            $this->loadMissing('student');
            $data['applicant'] = ['id' => $this->student->id, 'full_name' => $this->student->full_name, 'email' => $this->student->email, 'phone' => $this->student->phone];
        }

        return $data;
    }
}
