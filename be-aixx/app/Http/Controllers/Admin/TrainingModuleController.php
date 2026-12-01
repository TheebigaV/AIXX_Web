<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TrainingModule;
use App\Services\ModuleCreator\LegacyQuestionSync;
use Illuminate\Http\Request;

class TrainingModuleController extends Controller
{
    public function index(Request $request)
    {
        $trainingId = $request->query('training_id');
        // Only the live module-quiz bank is edited here; drafts and the certification bank are managed in the review screens.
        $modules = TrainingModule::with(['questions' => fn ($q) => $q->moduleQuiz()->orderBy('id')])->where('training_id', $trainingId)->orderBy('module_index')->get();
        return response()->json($modules);
    }

    public function store(Request $request, LegacyQuestionSync $sync)
    {
        $request->validate([
            'training_id' => 'required|exists:trainings,id',
            'module_index' => 'required|integer',
            'title' => 'required|string',
            'study_notes' => 'nullable|string',
            'questions' => 'nullable|array',
            'questions.*.question' => 'required|string',
            'questions.*.options' => 'required|array',
            'questions.*.correct_answer' => 'required|string',
            'questions.*.explanation' => 'nullable|string',
            'is_published' => 'boolean',
        ]);

        $module = TrainingModule::create($request->only('training_id', 'module_index', 'title', 'study_notes', 'is_published'));

        if ($request->has('questions')) {
            $sync->sync($module, (array) $request->questions); // stores options as a list, like every other question
        }

        return response()->json($module->load(['questions' => fn ($q) => $q->moduleQuiz()->orderBy('id')]), 201);
    }

    public function show(string $id)
    {
        $module = TrainingModule::with(['questions' => fn ($q) => $q->moduleQuiz()->orderBy('id')])->findOrFail($id);
        return response()->json($module);
    }

    public function update(Request $request, string $id, LegacyQuestionSync $sync)
    {
        $module = TrainingModule::findOrFail($id);

        $request->validate([
            'module_index' => 'required|integer',
            'title' => 'required|string',
            'study_notes' => 'nullable|string',
            'questions' => 'nullable|array',
            'is_published' => 'boolean',
        ]);

        $module->update($request->only('module_index', 'title', 'study_notes', 'is_published'));

        // Questions are synced by id so learner attempts and review history survive edits.
        $result = $request->has('questions') ? $sync->sync($module, (array) $request->questions) : null;

        $payload = $module->load(['questions' => fn ($q) => $q->moduleQuiz()->orderBy('id')])->toArray();
        $payload['question_sync'] = $result;

        return response()->json($payload);
    }

    public function destroy(string $id)
    {
        $module = TrainingModule::findOrFail($id);
        $module->delete();
        return response()->json(null, 204);
    }
}
