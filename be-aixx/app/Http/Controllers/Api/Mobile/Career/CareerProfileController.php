<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\Skill;
use App\Models\Student;
use App\Models\StudentCareerGoal;
use App\Models\StudentEducation;
use App\Models\StudentExperience;
use App\Models\StudentSkill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 1 — the learner's full career profile: basics, education, work experience,
 * skills and career goals. (Outside certifications: QualificationController.)
 */
class CareerProfileController extends Controller
{
    public const EMPLOYMENT_STATUSES = ['student', 'graduate', 'employed', 'unemployed', 'self_employed'];
    public const EDUCATION_LEVELS = ['o_level', 'a_level', 'certificate', 'diploma', 'bachelor', 'master', 'doctorate', 'other'];
    public const EMPLOYMENT_TYPES = ['full_time', 'part_time', 'contract', 'internship', 'volunteer', 'self_employed'];

    /** GET /api/me/career-profile */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => self::profile($request->user())]);
    }

    /** PUT /api/me/career-profile */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'headline' => 'sometimes|nullable|string|max:255',
            'summary' => 'sometimes|nullable|string|max:5000',
            'location' => 'sometimes|nullable|string|max:255',
            'employment_status' => ['sometimes', 'nullable', Rule::in(self::EMPLOYMENT_STATUSES)],
            'job_title' => 'sometimes|nullable|string|max:255',
        ]);
        $request->user()->update($data);

        return response()->json(['success' => true, 'data' => self::profile($request->user()->fresh())]);
    }

    public static function profile(Student $s): array
    {
        $educations = $s->educations()->get();
        $experiences = $s->experiences()->get();
        $skills = $s->studentSkills()->get();
        $certs = $s->certifications()->get();
        $goals = $s->careerGoals()->with('jobRole:id,title,slug')->get();
        $checks = [
            'headline' => (bool) $s->headline,
            'employment_status' => (bool) $s->employment_status,
            'education' => $educations->isNotEmpty(),
            'experience' => $experiences->isNotEmpty() || in_array($s->employment_status, ['student', 'graduate'], true),
            'skills' => $skills->count() >= 3,
            'career_goal' => $goals->isNotEmpty(),
        ];

        return [
            'basics' => [
                'id' => $s->id,
                'full_name' => $s->full_name,
                'email' => $s->email,
                'headline' => $s->headline,
                'summary' => $s->summary,
                'location' => $s->location ?? $s->country,
                'employment_status' => $s->employment_status,
                'job_title' => $s->job_title,
            ],
            'completeness' => [
                'percent' => (int) round(collect($checks)->filter()->count() / count($checks) * 100),
                'checks' => $checks,
            ],
            'educations' => $educations,
            'experiences' => $experiences,
            'skills' => $skills->map(fn (StudentSkill $k) => $k->present())->values(),
            'certifications' => $certs->map(fn ($c) => $c->present())->values(),
            'career_goals' => $goals,
        ];
    }

    // --- education ----------------------------------------------------------

    public function educations(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $request->user()->educations()->get()]);
    }

    public function storeEducation(Request $request): JsonResponse
    {
        return $this->created($request->user()->educations()->create($this->educationRules($request, true)));
    }

    public function updateEducation(int $id, Request $request): JsonResponse
    {
        return $this->updated($this->own(StudentEducation::class, $id, $request), $this->educationRules($request, false));
    }

    public function destroyEducation(int $id, Request $request): JsonResponse
    {
        return $this->deleted($this->own(StudentEducation::class, $id, $request));
    }

    protected function educationRules(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $request->validate([
            'institution_name' => "$req|string|max:255",
            'qualification' => "$req|string|max:255",
            'level' => ['sometimes', 'nullable', Rule::in(self::EDUCATION_LEVELS)],
            'field_of_study' => 'sometimes|nullable|string|max:255',
            'grade' => 'sometimes|nullable|string|max:100',
            'start_date' => 'sometimes|nullable|date',
            'end_date' => 'sometimes|nullable|date|after_or_equal:start_date',
            'is_current' => 'sometimes|boolean',
        ]);
    }

    // --- experience ---------------------------------------------------------

    public function experiences(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $request->user()->experiences()->get()]);
    }

    public function storeExperience(Request $request): JsonResponse
    {
        return $this->created($request->user()->experiences()->create($this->experienceRules($request, true)));
    }

    public function updateExperience(int $id, Request $request): JsonResponse
    {
        return $this->updated($this->own(StudentExperience::class, $id, $request), $this->experienceRules($request, false));
    }

    public function destroyExperience(int $id, Request $request): JsonResponse
    {
        return $this->deleted($this->own(StudentExperience::class, $id, $request));
    }

    protected function experienceRules(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $request->validate([
            'company' => "$req|string|max:255",
            'title' => "$req|string|max:255",
            'employment_type' => ['sometimes', 'nullable', Rule::in(self::EMPLOYMENT_TYPES)],
            'location' => 'sometimes|nullable|string|max:255',
            'start_date' => 'sometimes|nullable|date',
            'end_date' => 'sometimes|nullable|date|after_or_equal:start_date',
            'is_current' => 'sometimes|boolean',
            'description' => 'sometimes|nullable|string|max:5000',
        ]);
    }

    // --- skills -------------------------------------------------------------

    public function skills(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $request->user()->studentSkills()->get()->map(fn (StudentSkill $s) => $s->present())->values()]);
    }

    /** POST /api/me/skills — {skill_id} or {name} (new names are added to the catalogue); upserts the level. */
    public function storeSkill(Request $request): JsonResponse
    {
        $data = $request->validate([
            'skill_id' => 'required_without:name|nullable|integer|exists:skills,id',
            'name' => 'required_without:skill_id|nullable|string|max:100',
            'level' => 'required|integer|min:1|max:5',
            'years' => 'sometimes|nullable|numeric|min:0|max:60',
        ]);
        $skill = !empty($data['skill_id']) ? Skill::find($data['skill_id']) : Skill::findOrCreateByName($data['name']);
        $row = StudentSkill::updateOrCreate(
            ['student_id' => $request->user()->id, 'skill_id' => $skill->id],
            ['level' => $data['level'], 'years' => $data['years'] ?? null, 'source' => 'self'],
        );

        return response()->json(['success' => true, 'data' => $row->load('skill')->present()], 201);
    }

    public function updateSkill(int $id, Request $request): JsonResponse
    {
        $row = $this->own(StudentSkill::class, $id, $request);
        $row->update($request->validate(['level' => 'sometimes|integer|min:1|max:5', 'years' => 'sometimes|nullable|numeric|min:0|max:60']));

        return response()->json(['success' => true, 'data' => $row->load('skill')->present()]);
    }

    public function destroySkill(int $id, Request $request): JsonResponse
    {
        return $this->deleted($this->own(StudentSkill::class, $id, $request));
    }

    // --- career goals -------------------------------------------------------

    public function goals(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $request->user()->careerGoals()->with('jobRole:id,title,slug')->get()]);
    }

    public function storeGoal(Request $request): JsonResponse
    {
        $data = $this->goalRules($request, true);
        $goal = $request->user()->careerGoals()->create($data);
        $this->keepOnePrimary($goal);

        return $this->created($goal->load('jobRole:id,title,slug'));
    }

    public function updateGoal(int $id, Request $request): JsonResponse
    {
        $goal = $this->own(StudentCareerGoal::class, $id, $request);
        $goal->update($this->goalRules($request, false));
        $this->keepOnePrimary($goal);

        return response()->json(['success' => true, 'data' => $goal->load('jobRole:id,title,slug')]);
    }

    public function destroyGoal(int $id, Request $request): JsonResponse
    {
        return $this->deleted($this->own(StudentCareerGoal::class, $id, $request));
    }

    protected function goalRules(Request $request, bool $create): array
    {
        $data = $request->validate([
            'job_role_id' => 'sometimes|nullable|integer|exists:job_roles,id',
            'title' => ($create ? 'required_without:job_role_id' : 'sometimes') . '|nullable|string|max:255',
            'target_date' => 'sometimes|nullable|date|after:today',
            'is_primary' => 'sometimes|boolean',
        ]);
        if (empty($data['title']) && !empty($data['job_role_id'])) {
            $data['title'] = \App\Models\JobRole::find($data['job_role_id'])->title;
        }

        return array_filter($data, fn ($v, $k) => $k !== 'title' || $v !== null, ARRAY_FILTER_USE_BOTH);
    }

    protected function keepOnePrimary(StudentCareerGoal $goal): void
    {
        if ($goal->is_primary) {
            StudentCareerGoal::where('student_id', $goal->student_id)->where('id', '!=', $goal->id)->update(['is_primary' => false]);
        }
    }

    // --- helpers ------------------------------------------------------------

    /** A row of $class owned by the signed-in learner, or 404. */
    protected function own(string $class, int $id, Request $request): Model
    {
        return $class::where('student_id', $request->user()->id)->findOrFail($id);
    }

    protected function created(Model $m): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $m], 201);
    }

    protected function updated(Model $m, array $data): JsonResponse
    {
        $m->update($data);

        return response()->json(['success' => true, 'data' => $m->fresh()]);
    }

    protected function deleted(Model $m): JsonResponse
    {
        $m->delete();

        return response()->json(['success' => true, 'message' => 'Deleted.']);
    }
}
