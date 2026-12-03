<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\CourseApplication;
use App\Models\InstitutionCourse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 2 — learner applications to institution courses. */
class ApplicationController extends Controller
{
    /** POST /api/institution-courses/{id}/apply — {message?, preferred_intake?} */
    public function apply(int $id, Request $request): JsonResponse
    {
        $data = $request->validate(['message' => 'sometimes|nullable|string|max:3000', 'preferred_intake' => 'sometimes|nullable|string|max:100']);
        $course = InstitutionCourse::publiclyVisible()->findOrFail($id);
        $student = $request->user();

        $open = CourseApplication::where('student_id', $student->id)->where('institution_course_id', $course->id)->whereIn('status', CourseApplication::OPEN)->first();
        if ($open) {
            return response()->json(['success' => false, 'code' => 'already_applied', 'message' => 'You already have an open application for this course.', 'data' => $open->present()], 409);
        }

        $app = CourseApplication::create(['student_id' => $student->id, 'institution_course_id' => $course->id] + $data);

        return response()->json(['success' => true, 'data' => $app->present()], 201);
    }

    /** GET /api/me/applications?status= */
    public function index(Request $request): JsonResponse
    {
        $rows = CourseApplication::where('student_id', $request->user()->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->with('course.institution')->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn (CourseApplication $a) => $a->present())->values()]);
    }

    /** GET /api/me/applications/{id} */
    public function show(int $id, Request $request): JsonResponse
    {
        $app = CourseApplication::where('student_id', $request->user()->id)->findOrFail($id);

        return response()->json(['success' => true, 'data' => $app->present() + ['certification' => $app->certification?->present()]]);
    }

    /** POST /api/me/applications/{id}/withdraw */
    public function withdraw(int $id, Request $request): JsonResponse
    {
        $app = CourseApplication::where('student_id', $request->user()->id)->findOrFail($id);
        if (!in_array($app->status, ['submitted', 'under_review', 'accepted'], true)) {
            return response()->json(['success' => false, 'code' => 'cannot_withdraw', 'message' => "An application that is {$app->status} cannot be withdrawn."], 422);
        }
        $app->update(['status' => 'withdrawn']);

        return response()->json(['success' => true, 'data' => $app->present()]);
    }
}
