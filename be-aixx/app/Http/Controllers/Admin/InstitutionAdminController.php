<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin approval of institutions (their courses are only public once approved). */
class InstitutionAdminController extends Controller
{
    /** GET /api/admin/institutions?status= */
    public function index(Request $request): JsonResponse
    {
        $rows = Institution::when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->withCount('courses')->latest('id')->paginate((int) min(100, $request->integer('per_page', 20)));
        $rows->setCollection($rows->getCollection()->map(fn (Institution $i) => $i->present(true) + [
            'status_note' => $i->status_note, 'courses_count' => $i->courses_count, 'created_at' => $i->created_at?->toIso8601String(),
        ]));

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** PATCH /api/admin/institutions/{id}/status — {status: approved|rejected|suspended|pending, note?} */
    public function updateStatus(int $id, Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'approved', 'rejected', 'suspended'])],
            'note' => 'sometimes|nullable|string|max:2000',
        ]);
        $institution = Institution::findOrFail($id);
        $institution->forceFill([
            'status' => $data['status'],
            'status_note' => $data['note'] ?? null,
            'approved_at' => $data['status'] === 'approved' ? now() : $institution->approved_at,
        ])->save();

        return response()->json(['success' => true, 'data' => $institution->present(true)]);
    }
}
