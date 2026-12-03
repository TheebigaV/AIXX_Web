<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\JobPosting;
use App\Services\Career\SkillGapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 1 — job board for learners: browse, required skills, personal matches and saved jobs. */
class JobController extends Controller
{
    public function __construct(protected SkillGapService $gaps)
    {
    }

    /** GET /api/jobs?search=&location=&employment_type=&work_mode=&job_role_id=&skill_id= */
    public function index(Request $request): JsonResponse
    {
        $jobs = JobPosting::open()
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', '%' . $request->query('search') . '%')
                ->orWhere('company_name', 'like', '%' . $request->query('search') . '%')))
            ->when($request->filled('location'), fn ($q) => $q->where('location', 'like', '%' . $request->query('location') . '%'))
            ->when($request->filled('employment_type'), fn ($q) => $q->where('employment_type', $request->query('employment_type')))
            ->when($request->filled('work_mode'), fn ($q) => $q->where('work_mode', $request->query('work_mode')))
            ->when($request->filled('job_role_id'), fn ($q) => $q->where('job_role_id', $request->integer('job_role_id')))
            ->when($request->filled('skill_id'), fn ($q) => $q->whereHas('skills', fn ($s) => $s->where('skills.id', $request->integer('skill_id'))))
            ->latest('id')
            ->paginate((int) min(50, $request->integer('per_page', 20)));
        $jobs->setCollection($jobs->getCollection()->map(fn (JobPosting $j) => self::summary($j)));

        return response()->json(['success' => true, 'data' => $jobs]);
    }

    /** GET /api/jobs/{id} — details with required skills. */
    public function show(int $id): JsonResponse
    {
        $job = JobPosting::whereIn('status', ['open', 'closed'])->with(['skills', 'jobRole:id,title,slug'])->findOrFail($id);

        return response()->json(['success' => true, 'data' => self::detail($job)]);
    }

    /** GET /api/me/job-matches — open jobs ranked by how well the learner's skills match. */
    public function matches(Request $request): JsonResponse
    {
        $student = $request->user();
        $minScore = (int) $request->integer('min_score', 0);
        $data = JobPosting::open()->with(['skills', 'jobRole.skills'])->latest('id')->limit(200)->get()
            ->map(function (JobPosting $job) use ($student) {
                $req = $this->gaps->requirementsForPosting($job);
                if ($req->isEmpty()) {
                    return null;
                }
                $cmp = $this->gaps->compare($student, $req);

                return self::summary($job) + [
                    'match_score' => $cmp['match_score'],
                    'matched_skills' => count($cmp['matched']),
                    'missing_skills' => collect($cmp['gaps'])->pluck('name')->take(5)->values(),
                ];
            })
            ->filter(fn ($j) => $j && $j['match_score'] >= $minScore)
            ->sortByDesc('match_score')->take(50)->values();

        return response()->json(['success' => true, 'count' => $data->count(), 'data' => $data]);
    }

    /** POST /api/jobs/{id}/save */
    public function save(int $id, Request $request): JsonResponse
    {
        $job = JobPosting::open()->findOrFail($id);
        $request->user()->savedJobs()->syncWithoutDetaching([$job->id]);

        return response()->json(['success' => true, 'message' => 'Job saved.']);
    }

    /** DELETE /api/jobs/{id}/save */
    public function unsave(int $id, Request $request): JsonResponse
    {
        $request->user()->savedJobs()->detach($id);

        return response()->json(['success' => true, 'message' => 'Job removed from saved jobs.']);
    }

    /** GET /api/me/saved-jobs */
    public function saved(Request $request): JsonResponse
    {
        $jobs = $request->user()->savedJobs()->latest('saved_jobs.created_at')->get();

        return response()->json(['success' => true, 'data' => $jobs->map(fn (JobPosting $j) => self::summary($j))->values()]);
    }

    public static function summary(JobPosting $j): array
    {
        return [
            'id' => $j->id,
            'title' => $j->title,
            'company_name' => $j->company_name,
            'location' => $j->location,
            'employment_type' => $j->employment_type,
            'work_mode' => $j->work_mode,
            'salary_range' => $j->salary_range,
            'status' => $j->status,
            'closes_at' => $j->closes_at?->toDateString(),
            'posted_at' => $j->created_at?->toIso8601String(),
        ];
    }

    public static function detail(JobPosting $j): array
    {
        return self::summary($j) + [
            'description' => $j->description,
            'job_role' => $j->jobRole ? ['id' => $j->jobRole->id, 'title' => $j->jobRole->title, 'slug' => $j->jobRole->slug] : null,
            'source' => $j->source,
            'source_url' => $j->source_url,
            'requirements' => [
                'status' => $j->requirements_status,
                'summary' => $j->requirements_summary,
                'skills' => $j->skills->map(fn ($s) => $s->present() + ['required_level' => (int) $s->pivot->required_level, 'importance' => $s->pivot->importance])->values(),
            ],
        ];
    }
}
