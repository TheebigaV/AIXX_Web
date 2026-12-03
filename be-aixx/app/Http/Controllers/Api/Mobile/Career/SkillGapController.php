<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\JobPosting;
use App\Models\JobRole;
use App\Models\SkillGapAnalysis;
use App\Models\StudentCareerGoal;
use App\Services\Career\CareerAi;
use App\Services\Career\ProfileSnapshot;
use App\Services\Career\SkillGapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 1 — AI-assisted skill-gap analysis against a job role, job posting or career goal. */
class SkillGapController extends Controller
{
    public function __construct(protected SkillGapService $gaps, protected CareerAi $ai)
    {
    }

    /** POST /api/me/skill-gap — one of job_role_id | job_posting_id | career_goal_id; use_ai defaults to true. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'job_role_id' => 'nullable|integer|exists:job_roles,id',
            'job_posting_id' => 'nullable|integer|exists:job_postings,id',
            'career_goal_id' => 'nullable|integer',
            'use_ai' => 'sometimes|boolean',
        ]);
        $student = $request->user();
        $role = null;
        $job = null;

        if (!empty($data['career_goal_id'])) {
            $goal = StudentCareerGoal::where('student_id', $student->id)->findOrFail($data['career_goal_id']);
            $role = $goal->jobRole;
            if (!$role) {
                return response()->json(['success' => false, 'code' => 'goal_without_role', 'message' => 'Link this career goal to a job role first, so its required skills are known.'], 422);
            }
        } elseif (!empty($data['job_posting_id'])) {
            $job = JobPosting::with('jobRole')->findOrFail($data['job_posting_id']);
        } elseif (!empty($data['job_role_id'])) {
            $role = JobRole::where('is_active', true)->findOrFail($data['job_role_id']);
        } else {
            return response()->json(['success' => false, 'code' => 'target_required', 'message' => 'Choose a job role, job posting or career goal to compare against.'], 422);
        }

        $requirements = $job ? $this->gaps->requirementsForPosting($job) : $this->gaps->requirementsForRole($role);
        if ($requirements->isEmpty()) {
            return response()->json(['success' => false, 'code' => 'no_requirements', 'message' => 'No required skills are defined for this target yet.'], 422);
        }

        $analysis = $this->gaps->analyse($student, $job ? "{$job->title} at {$job->company_name}" : $role->title, $requirements, $role, $job, $data['use_ai'] ?? true);

        return response()->json(['success' => true, 'data' => $this->gaps->present($analysis)], 201);
    }

    /** GET /api/me/skill-gap */
    public function index(Request $request): JsonResponse
    {
        $rows = SkillGapAnalysis::where('student_id', $request->user()->id)->latest('id')->limit(50)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($a) => [
            'id' => $a->id, 'target_title' => $a->target_title, 'match_score' => $a->match_score,
            'gap_count' => count($a->gaps ?? []), 'created_at' => $a->created_at?->toIso8601String(),
        ])->values()]);
    }

    /** GET /api/me/skill-gap/{id} */
    public function show(int $id, Request $request): JsonResponse
    {
        $a = SkillGapAnalysis::where('student_id', $request->user()->id)->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->gaps->present($a)]);
    }

    /** POST /api/me/competency-analysis — AI overview of strengths and development areas from the whole profile. */
    public function competency(Request $request): JsonResponse
    {
        $student = $request->user();
        $profile = ProfileSnapshot::for($student);
        if (empty($profile['skills']) && empty($profile['education']) && empty($profile['experience'])) {
            return response()->json(['success' => false, 'code' => 'profile_empty', 'message' => 'Add your education, experience or skills first.'], 422);
        }

        $data = $this->ai->json(CareerAi::KIND_COMPETENCY, 'Learner profile: ' . json_encode($profile) . "\n"
            . 'Assess this profile: summarise current competencies, list key strengths and development areas, and suggest up to 5 suitable job-role titles.', [
                'type' => 'object',
                'properties' => [
                    'summary' => ['type' => 'string'],
                    'strengths' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'development_areas' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'suggested_roles' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['summary', 'strengths', 'development_areas', 'suggested_roles'],
            ], ['student_id' => $student->id]);

        if (!$data) {
            return response()->json(['success' => false, 'code' => 'ai_unavailable', 'message' => $this->ai->lastError], 503);
        }

        return response()->json(['success' => true, 'data' => $data + ['generated_by' => 'ai']]);
    }
}
