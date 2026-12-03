<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Models\InstitutionCourse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 2 — public directory of approved institutions and their published courses. */
class InstitutionDirectoryController extends Controller
{
    /** GET /api/institutions?search=&city=&type= */
    public function index(Request $request): JsonResponse
    {
        $rows = Institution::where('status', 'approved')
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%' . $request->query('search') . '%'))
            ->when($request->filled('city'), fn ($q) => $q->where('city', $request->query('city')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->withCount(['courses' => fn ($q) => $q->where('status', 'published')])
            ->orderBy('name')->paginate((int) min(50, $request->integer('per_page', 20)));
        $rows->setCollection($rows->getCollection()->map(fn (Institution $i) => $i->present() + ['courses_count' => $i->courses_count]));

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** GET /api/institutions/{slug} */
    public function show(string $slug): JsonResponse
    {
        $inst = Institution::where('status', 'approved')->where('slug', $slug)->firstOrFail();
        $courses = $inst->courses()->where('status', 'published')->orderBy('title')->get();

        return response()->json(['success' => true, 'data' => $inst->present(true) + [
            'courses' => $courses->map(fn (InstitutionCourse $c) => $c->summary())->values(),
        ]]);
    }

    /** GET /api/institution-courses?search=&skill_id=&level=&delivery_mode=&city=&max_fee=&institution_id=&sort=fees|duration|newest */
    public function courses(Request $request): JsonResponse
    {
        $rows = InstitutionCourse::publiclyVisible()->with('institution')
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', '%' . $request->query('search') . '%')
                ->orWhere('qualification_name', 'like', '%' . $request->query('search') . '%')))
            ->when($request->filled('skill_id'), fn ($q) => $q->whereHas('skills', fn ($s) => $s->where('skills.id', $request->integer('skill_id'))))
            ->when($request->filled('level'), fn ($q) => $q->where('level', $request->query('level')))
            ->when($request->filled('delivery_mode'), fn ($q) => $q->where('delivery_mode', $request->query('delivery_mode')))
            ->when($request->filled('city'), fn ($q) => $q->where(fn ($w) => $w->where('city', $request->query('city'))
                ->orWhereHas('institution', fn ($i) => $i->where('city', $request->query('city')))))
            ->when($request->filled('max_fee'), fn ($q) => $q->where('fees', '<=', (float) $request->query('max_fee')))
            ->when($request->filled('institution_id'), fn ($q) => $q->where('institution_id', $request->integer('institution_id')))
            ->when($request->query('sort') === 'fees', fn ($q) => $q->orderByRaw('fees is null')->orderBy('fees'))
            ->when($request->query('sort') === 'duration', fn ($q) => $q->orderByRaw('duration_months is null')->orderBy('duration_months'))
            ->latest('id')
            ->paginate((int) min(50, $request->integer('per_page', 20)));
        $rows->setCollection($rows->getCollection()->map(fn (InstitutionCourse $c) => $c->summary()));

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** GET /api/institution-courses/{id} */
    public function course(int $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => InstitutionCourse::publiclyVisible()->findOrFail($id)->detail()]);
    }

    /** GET /api/institution-courses/compare?ids[]=1&ids[]=2 (2-4 courses) */
    public function compare(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|array|min:2|max:4', 'ids.*' => 'integer']);
        $courses = InstitutionCourse::publiclyVisible()->whereIn('id', $data['ids'])->get();
        if ($courses->count() < 2) {
            return response()->json(['success' => false, 'message' => 'Choose at least two published courses to compare.'], 422);
        }
        $details = $courses->map(fn (InstitutionCourse $c) => $c->detail())->values();
        $fees = $courses->pluck('fees')->filter();
        $months = $courses->pluck('duration_months')->filter();

        return response()->json(['success' => true, 'data' => [
            'courses' => $details,
            'highlights' => [
                'lowest_fee_course_id' => $fees->isNotEmpty() ? $courses->where('fees', $fees->min())->first()->id : null,
                'shortest_course_id' => $months->isNotEmpty() ? $courses->where('duration_months', $months->min())->first()->id : null,
            ],
        ]]);
    }
}
