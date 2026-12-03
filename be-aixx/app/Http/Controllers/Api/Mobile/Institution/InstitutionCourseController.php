<?php

namespace App\Http\Controllers\Api\Mobile\Institution;

use App\Http\Controllers\Controller;
use App\Models\InstitutionCourse;
use App\Models\Skill;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 2 — an institution manages its own course listings (tenant-isolated by institution). */
class InstitutionCourseController extends Controller
{
    public const LEVELS = ['short_course', 'certificate', 'diploma', 'higher_diploma', 'bachelor', 'master', 'doctorate', 'professional'];

    /** GET /api/institution/courses?status= */
    public function index(Request $request): JsonResponse
    {
        $rows = InstitutionCourse::where('institution_id', $request->user()->institution_id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->withCount('applications')->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn (InstitutionCourse $c) => $c->summary() + ['status' => $c->status, 'applications_count' => $c->applications_count])->values()]);
    }

    /** POST /api/institution/courses */
    public function store(Request $request): JsonResponse
    {
        $data = $this->rules($request, true);
        $course = new InstitutionCourse(collect($data)->except('skills')->all());
        $course->institution_id = $request->user()->institution_id;
        $course->save();
        $this->syncSkills($course, $data['skills'] ?? null);

        return response()->json(['success' => true, 'data' => $course->fresh()->detail()], 201);
    }

    /** GET /api/institution/courses/{id} */
    public function show(int $id, Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->own($id, $request)->detail()]);
    }

    /** PUT /api/institution/courses/{id} */
    public function update(int $id, Request $request): JsonResponse
    {
        $course = $this->own($id, $request);
        $data = $this->rules($request, false);
        $course->update(collect($data)->except('skills')->all());
        $this->syncSkills($course, $data['skills'] ?? null);

        return response()->json(['success' => true, 'data' => $course->fresh()->detail()]);
    }

    /** DELETE /api/institution/courses/{id} — archives (keeps applications and verified qualifications intact). */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $course = $this->own($id, $request);
        $course->update(['status' => 'archived']);

        return response()->json(['success' => true, 'message' => 'Course archived.']);
    }

    protected function own(int $id, Request $request): InstitutionCourse
    {
        return InstitutionCourse::where('institution_id', $request->user()->institution_id)->findOrFail($id);
    }

    protected function rules(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $request->validate([
            'title' => "$req|string|max:255",
            'qualification_name' => 'sometimes|nullable|string|max:255',
            'awarding_body' => 'sometimes|nullable|string|max:255',
            'level' => ['sometimes', 'nullable', Rule::in(self::LEVELS)],
            'description' => 'sometimes|nullable|string|max:10000',
            'fees' => 'sometimes|nullable|numeric|min:0',
            'currency' => 'sometimes|string|size:3',
            'duration_text' => 'sometimes|nullable|string|max:100',
            'duration_months' => 'sometimes|nullable|integer|min:0|max:120',
            'delivery_mode' => ['sometimes', 'nullable', Rule::in(['onsite', 'online', 'hybrid'])],
            'entry_requirements' => 'sometimes|nullable|string|max:5000',
            'city' => 'sometimes|nullable|string|max:100',
            'intake_dates' => 'sometimes|nullable|array',
            'intake_dates.*' => 'string|max:50',
            'application_url' => 'sometimes|nullable|url|max:500',
            'status' => ['sometimes', Rule::in(['draft', 'published', 'archived'])],
            'skills' => 'sometimes|array|max:30',
            'skills.*.skill_id' => 'nullable|integer|exists:skills,id',
            'skills.*.name' => 'nullable|string|max:100',
            'skills.*.level' => 'nullable|integer|min:1|max:5',
        ]);
    }

    /** skills: [{skill_id|name, level}] replaces the course's skill list. */
    protected function syncSkills(InstitutionCourse $course, ?array $skills): void
    {
        if ($skills === null) {
            return;
        }
        $sync = [];
        foreach ($skills as $s) {
            $skill = !empty($s['skill_id']) ? Skill::find($s['skill_id']) : (!empty($s['name']) ? Skill::findOrCreateByName($s['name'], null, 'user') : null);
            if ($skill) {
                $sync[$skill->id] = ['level' => (int) ($s['level'] ?? 3)];
            }
        }
        $course->skills()->sync($sync);
    }
}
