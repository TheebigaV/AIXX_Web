<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\InstitutionCourse;
use App\Models\JobRole;
use App\Models\Skill;
use App\Services\Career\CourseFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Public skills and job-role catalogues, and "who teaches this skill" lookups. */
class CatalogueController extends Controller
{
    public function __construct(protected CourseFinder $courses)
    {
    }

    /** GET /api/skills?search=&category= */
    public function skills(Request $request): JsonResponse
    {
        $skills = Skill::where('is_active', true)
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . $request->query('search') . '%'))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->query('category')))
            ->orderBy('name')->limit((int) min(200, $request->integer('limit', 50)))->get();

        return response()->json(['success' => true, 'count' => $skills->count(), 'data' => $skills->map(fn (Skill $s) => $s->present())->values()]);
    }

    /** GET /api/skills/{id}/courses — AIXX courses and institution courses that build this skill. */
    public function skillCourses(int $id): JsonResponse
    {
        $skill = Skill::where('is_active', true)->findOrFail($id);

        return response()->json(['success' => true, 'data' => [
            'skill' => $skill->present(),
            'aixx_courses' => $this->courses->aixxCourses($skill, 10)->map(fn ($t) => $this->courses->presentTraining($t))->values(),
            'institution_courses' => $this->courses->institutionCourses($skill, 20)->map(fn (InstitutionCourse $c) => $c->summary())->values(),
        ]]);
    }

    /** GET /api/job-roles?search=&industry= */
    public function jobRoles(Request $request): JsonResponse
    {
        $roles = JobRole::where('is_active', true)
            ->when($request->filled('search'), fn ($q) => $q->where('title', 'like', '%' . $request->query('search') . '%'))
            ->when($request->filled('industry'), fn ($q) => $q->where('industry', $request->query('industry')))
            ->withCount('skills')->orderBy('title')->limit(100)->get(['id', 'title', 'slug', 'industry', 'description']);

        return response()->json(['success' => true, 'count' => $roles->count(), 'data' => $roles]);
    }

    /** GET /api/job-roles/{slug} */
    public function jobRole(string $slug): JsonResponse
    {
        $role = JobRole::where('is_active', true)->where('slug', $slug)->with('skills')->firstOrFail();

        return response()->json(['success' => true, 'data' => [
            'id' => $role->id,
            'title' => $role->title,
            'slug' => $role->slug,
            'industry' => $role->industry,
            'description' => $role->description,
            'required_skills' => $role->skills->map(fn ($s) => $s->present() + ['required_level' => (int) $s->pivot->required_level, 'importance' => $s->pivot->importance])->values(),
        ]]);
    }
}
