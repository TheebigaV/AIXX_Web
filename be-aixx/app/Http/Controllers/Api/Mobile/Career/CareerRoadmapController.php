<?php

namespace App\Http\Controllers\Api\Mobile\Career;

use App\Http\Controllers\Controller;
use App\Models\CareerRoadmap;
use App\Models\CareerRoadmapItem;
use App\Models\SkillGapAnalysis;
use App\Services\Career\CareerRoadmapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 1 — personalised career roadmap built from a skill-gap analysis. */
class CareerRoadmapController extends Controller
{
    public function __construct(protected CareerRoadmapService $roadmaps)
    {
    }

    /** POST /api/me/career-roadmap — {skill_gap_analysis_id, target_date?, use_ai?}; replaces the active roadmap. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'skill_gap_analysis_id' => 'required|integer',
            'target_date' => 'sometimes|nullable|date|after:today',
            'use_ai' => 'sometimes|boolean',
        ]);
        $analysis = SkillGapAnalysis::where('student_id', $request->user()->id)->findOrFail($data['skill_gap_analysis_id']);
        if (empty($analysis->gaps)) {
            return response()->json(['success' => false, 'code' => 'no_gaps', 'message' => 'You already meet every required skill for this target.'], 422);
        }
        $roadmap = $this->roadmaps->generate($request->user(), $analysis, $data['target_date'] ?? null, $data['use_ai'] ?? true);

        return response()->json(['success' => true, 'data' => $this->roadmaps->present($roadmap)], 201);
    }

    /** GET /api/me/career-roadmap — the active (or latest) roadmap. */
    public function show(Request $request): JsonResponse
    {
        $roadmap = CareerRoadmap::where('student_id', $request->user()->id)
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->latest('id')->first();

        return response()->json(['success' => true, 'data' => $roadmap ? $this->roadmaps->present($roadmap) : null]);
    }

    /** GET /api/me/career-roadmaps — history. */
    public function index(Request $request): JsonResponse
    {
        $rows = CareerRoadmap::where('student_id', $request->user()->id)->withCount('items')->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($r) => [
            'id' => $r->id, 'target_title' => $r->target_title, 'status' => $r->status, 'items' => $r->items_count, 'created_at' => $r->created_at?->toIso8601String(),
        ])->values()]);
    }

    /** PATCH /api/me/career-roadmap/items/{id} — {status} */
    public function updateItem(int $id, Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['pending', 'in_progress', 'completed', 'skipped'])]]);
        $item = CareerRoadmapItem::whereHas('roadmap', fn ($q) => $q->where('student_id', $request->user()->id))->findOrFail($id);
        $item->update(['status' => $data['status'], 'completed_at' => $data['status'] === 'completed' ? now() : null]);

        $roadmap = $item->roadmap;
        $open = $roadmap->items()->whereNotIn('status', ['completed', 'skipped'])->exists();
        if ($roadmap->status !== 'archived') {
            $roadmap->update(['status' => $open ? 'active' : 'completed']);
        }

        return response()->json(['success' => true, 'data' => $this->roadmaps->present($roadmap->fresh())]);
    }
}
