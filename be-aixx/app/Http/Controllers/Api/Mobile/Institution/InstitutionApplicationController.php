<?php

namespace App\Http\Controllers\Api\Mobile\Institution;

use App\Http\Controllers\Controller;
use App\Models\CourseApplication;
use App\Services\Career\QualificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 2 — an institution reviews applicants and confirms completion (which verifies the qualification). */
class InstitutionApplicationController extends Controller
{
    /** Allowed status moves: from => [to...] */
    protected const FLOW = [
        'submitted' => ['under_review', 'accepted', 'rejected'],
        'under_review' => ['accepted', 'rejected'],
        'accepted' => ['enrolled', 'rejected'],
    ];

    public function __construct(protected QualificationService $qualifications)
    {
    }

    /** GET /api/institution/applications?status=&course_id= */
    public function index(Request $request): JsonResponse
    {
        $rows = $this->scope($request)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('course_id'), fn ($q) => $q->where('institution_course_id', $request->integer('course_id')))
            ->with(['student', 'course.institution'])->latest('id')
            ->paginate((int) min(50, $request->integer('per_page', 20)));
        $rows->setCollection($rows->getCollection()->map(fn (CourseApplication $a) => $a->present(true)));

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** GET /api/institution/applications/{id} — includes the applicant's education and qualifications. */
    public function show(int $id, Request $request): JsonResponse
    {
        $app = $this->scope($request)->findOrFail($id);
        $s = $app->student;

        return response()->json(['success' => true, 'data' => $app->present(true) + [
            'applicant_profile' => [
                'headline' => $s->headline,
                'education' => $s->educations()->get(['institution_name', 'qualification', 'level', 'field_of_study', 'grade', 'end_date']),
                'qualifications' => $s->certifications()->get()->map(fn ($c) => $c->present())->values(),
            ],
            'certification' => $app->certification?->present(),
        ]]);
    }

    /** PATCH /api/institution/applications/{id}/status — {status: under_review|accepted|rejected|enrolled, note?} */
    public function updateStatus(int $id, Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['under_review', 'accepted', 'rejected', 'enrolled'])],
            'note' => 'sometimes|nullable|string|max:3000',
        ]);
        $app = $this->scope($request)->findOrFail($id);
        if (!in_array($data['status'], self::FLOW[$app->status] ?? [], true)) {
            return response()->json(['success' => false, 'code' => 'invalid_transition', 'message' => "Cannot move an application from {$app->status} to {$data['status']}."], 422);
        }
        $app->update([
            'status' => $data['status'],
            'institution_note' => $data['note'] ?? $app->institution_note,
            'decided_at' => in_array($data['status'], ['accepted', 'rejected'], true) ? now() : $app->decided_at,
            'enrolled_at' => $data['status'] === 'enrolled' ? now() : $app->enrolled_at,
        ]);

        return response()->json(['success' => true, 'data' => $app->fresh()->present(true)]);
    }

    /**
     * POST /api/institution/applications/{id}/complete — {issued_at?, expires_at?, credential_id?, credential_url?}
     * Confirms the learner completed the course: adds a verified qualification to their Career
     * Passport, raises their skills to the course levels and updates their career roadmap.
     */
    public function complete(int $id, Request $request): JsonResponse
    {
        $data = $request->validate([
            'issued_at' => 'sometimes|nullable|date|before_or_equal:today',
            'expires_at' => 'sometimes|nullable|date|after:issued_at',
            'credential_id' => 'sometimes|nullable|string|max:255',
            'credential_url' => 'sometimes|nullable|url|max:500',
        ]);
        $app = $this->scope($request)->findOrFail($id);
        if ($app->status !== 'enrolled') {
            return response()->json(['success' => false, 'code' => 'not_enrolled', 'message' => 'Only enrolled learners can be marked as completed.'], 422);
        }
        $cert = $this->qualifications->completeApplication($app, $data);

        return response()->json(['success' => true, 'data' => $app->fresh()->present(true) + ['certification' => $cert->present()]]);
    }

    protected function scope(Request $request)
    {
        return CourseApplication::whereHas('course', fn ($q) => $q->where('institution_id', $request->user()->institution_id));
    }
}
