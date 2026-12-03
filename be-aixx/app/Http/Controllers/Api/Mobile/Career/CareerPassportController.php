<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\CareerPassportShare;
use App\Models\CertificateAttempt;
use App\Models\Student;
use App\Models\StudentSkill;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Phase 2 — the career half of the Digital Career Passport (education, experience,
 * skills, outside and verified qualifications) and revocable public share links.
 * The learning half stays in LearnerProfileController::careerPassport, which merges this in.
 */
class CareerPassportController extends Controller
{
    public static function careerSection(Student $s, bool $public = false): array
    {
        $certs = $s->certifications()->get();

        return [
            'profile' => [
                'full_name' => $s->full_name,
                'headline' => $s->headline,
                'summary' => $s->summary,
                'location' => $s->location ?? $s->country,
                'employment_status' => $public ? null : $s->employment_status,
            ],
            'education' => $s->educations()->get(['institution_name', 'qualification', 'level', 'field_of_study', 'grade', 'start_date', 'end_date', 'is_current']),
            'experience' => $s->experiences()->get(['company', 'title', 'employment_type', 'start_date', 'end_date', 'is_current']),
            'skills' => $s->studentSkills()->get()->map(fn (StudentSkill $k) => ['name' => $k->skill?->name, 'level' => $k->level, 'source' => $k->source])->values(),
            'qualifications' => [
                'verified' => $certs->where('verification_status', 'verified')->map(fn ($c) => $c->present())->values(),
                'self_declared' => $certs->where('verification_status', 'self_declared')->map(fn ($c) => $c->present())->values(),
            ],
        ];
    }

    /** POST /api/me/career-passport/share — {expires_in_days?: 1-365} */
    public function share(Request $request): JsonResponse
    {
        $data = $request->validate(['expires_in_days' => 'sometimes|nullable|integer|min:1|max:365']);
        $share = CareerPassportShare::create([
            'student_id' => $request->user()->id,
            'token' => Str::random(48),
            'expires_at' => isset($data['expires_in_days']) ? now()->addDays($data['expires_in_days']) : null,
        ]);

        return response()->json(['success' => true, 'data' => $this->presentShare($share)], 201);
    }

    /** GET /api/me/career-passport/shares */
    public function shares(Request $request): JsonResponse
    {
        $rows = CareerPassportShare::where('student_id', $request->user()->id)->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($s) => $this->presentShare($s))->values()]);
    }

    /** DELETE /api/me/career-passport/shares/{id} */
    public function revoke(int $id, Request $request): JsonResponse
    {
        $share = CareerPassportShare::where('student_id', $request->user()->id)->findOrFail($id);
        $share->update(['revoked_at' => now()]);

        return response()->json(['success' => true, 'data' => $this->presentShare($share)]);
    }

    /** GET /api/career-passport/{token} — public, read-only (no email/phone). */
    public function publicView(string $token): JsonResponse
    {
        $share = CareerPassportShare::where('token', $token)->first();
        if (!$share || !$share->isActive()) {
            return response()->json(['success' => false, 'message' => 'This Career Passport link is invalid or has expired.'], 404);
        }
        $share->increment('views');
        $student = $share->student;

        $certificates = CertificateAttempt::where('student_id', $student->id)->where('passed', true)->whereNull('revoked_at')
            ->with('training:id,name,slug')->latest('issued_at')->get()
            ->map(fn (CertificateAttempt $c) => [
                'course' => $c->training?->name,
                'issued_at' => $c->issued_at?->toIso8601String(),
                'verify_api_url' => "/api/certificate/verify/{$c->certificate_token}",
            ])->values();

        return response()->json(['success' => true, 'data' => self::careerSection($student, true) + [
            'registration_id' => $student->registration_id,
            'aixx_certificates' => $certificates,
            'shared_at' => $share->created_at?->toIso8601String(),
        ]]);
    }

    protected function presentShare(CareerPassportShare $s): array
    {
        return [
            'id' => $s->id,
            'token' => $s->token,
            'public_api_url' => "/api/career-passport/{$s->token}",
            'active' => $s->isActive(),
            'expires_at' => $s->expires_at?->toIso8601String(),
            'revoked_at' => $s->revoked_at?->toIso8601String(),
            'views' => $s->views,
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }
}
