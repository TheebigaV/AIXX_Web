<?php

namespace App\Services\Career;

use App\Models\CourseApplication;
use App\Models\Student;
use App\Models\StudentCertification;
use App\Models\StudentSkill;
use Illuminate\Support\Facades\DB;

/**
 * When an institution confirms a learner completed its course: record a verified
 * qualification in the Career Passport, raise the learner's skills to the levels the
 * course builds, and tick off the matching career-roadmap steps.
 */
class QualificationService
{
    public function __construct(protected CareerRoadmapService $roadmaps)
    {
    }

    public function completeApplication(CourseApplication $application, array $certificate = []): StudentCertification
    {
        return DB::transaction(function () use ($application, $certificate) {
            $course = $application->course()->with(['institution', 'skills'])->first();
            $student = $application->student;

            $application->update(['status' => 'completed', 'completed_at' => now()]);

            $cert = StudentCertification::updateOrCreate(
                ['course_application_id' => $application->id],
                [
                    'student_id' => $student->id,
                    'institution_course_id' => $course->id,
                    'name' => $course->qualification_name ?: $course->title,
                    'issuer' => $course->awarding_body ?: $course->institution->name,
                    'issued_at' => $certificate['issued_at'] ?? now()->toDateString(),
                    'expires_at' => $certificate['expires_at'] ?? null,
                    'credential_id' => $certificate['credential_id'] ?? null,
                    'credential_url' => $certificate['credential_url'] ?? null,
                    'verification_status' => 'verified',
                    'verified_by' => 'institution',
                    'verified_at' => now(),
                ],
            );

            foreach ($course->skills as $skill) {
                $this->raiseSkill($student, $skill->id, (int) $skill->pivot->level, 'qualification');
            }

            // A completed course also satisfies roadmap steps that point at it directly.
            $student->careerRoadmaps()->where('status', 'active')->first()?->items()
                ->where('institution_course_id', $course->id)->whereNotIn('status', ['completed', 'skipped'])
                ->update(['status' => 'completed', 'completed_at' => now()]);

            return $cert;
        });
    }

    /** Raise (never lower) a learner's skill level and refresh their roadmap. */
    public function raiseSkill(Student $student, int $skillId, int $level, string $source): void
    {
        $row = StudentSkill::firstOrNew(['student_id' => $student->id, 'skill_id' => $skillId]);
        if (!$row->exists || $row->level < $level) {
            $row->fill(['level' => max($level, (int) $row->level), 'source' => $source])->save();
        }
        $this->roadmaps->refreshForSkill($student, $skillId, (int) $row->level);
    }
}
