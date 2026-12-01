<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Controllers\CourseController as WebCourseController;
use App\Models\ModuleQuizAttempt;
use App\Models\ModuleQuizAttemptItem;
use App\Models\Student;
use App\Models\Training;
use App\Models\TrainingModule;
use App\Models\TrainingQuestion;
use App\Services\LearnerProgressService;
use App\Services\QuizOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Attempt-based module quiz. Each attempt serves a subset of the module's
 * published question bank (trainings.module_quiz_question_count, null = all),
 * preferring questions the learner has seen least, with shuffled options.
 * Grading writes the same module progress as the legacy submit-quiz endpoint,
 * so module completion, the "assess" step and certification eligibility all follow.
 */
class ModuleQuizController extends Controller
{
    public function __construct(protected LearnerProgressService $progress, protected WebCourseController $webCourses)
    {
    }

    /** POST /api/courses/{slug}/modules/{i}/quiz/attempts — Start a new attempt or resume the open one. */
    public function start(string $slug, int $moduleIndex, Request $request): JsonResponse
    {
        $training = $this->progress->findCourse($slug);
        $module = $training ? $this->progress->findModule($training, $moduleIndex) : null;
        if (!$module) {
            return response()->json(['success' => false, 'message' => 'Module not found.'], 404);
        }

        /** @var Student $student */
        $student = $request->user();

        $open = ModuleQuizAttempt::where('student_id', $student->id)->where('training_module_id', $module->id)->where('status', 'in_progress')->first();
        if ($open) {
            return response()->json(['success' => true, 'resumed' => true, 'data' => $this->present($open)], 200);
        }

        $questions = $this->selectQuestions($student, $training, $module);
        if ($questions->isEmpty()) {
            return response()->json(['success' => false, 'code' => 'no_questions', 'message' => 'This module has no published quiz questions yet.'], 422);
        }

        $attempt = DB::transaction(function () use ($student, $training, $module, $questions) {
            $attempt = ModuleQuizAttempt::create([
                'student_id' => $student->id,
                'training_module_id' => $module->id,
                'status' => 'in_progress',
                'total_questions' => $questions->count(),
                'pass_mark' => $training->module_quiz_pass_mark ?? 70,
                'started_at' => now(),
            ]);

            foreach ($questions->values() as $i => $q) {
                ModuleQuizAttemptItem::create([
                    'module_quiz_attempt_id' => $attempt->id,
                    'training_question_id' => $q->id,
                    'sort_order' => $i + 1,
                    'options_mapping' => QuizOptions::shuffledMapping($q),
                ]);
            }

            return $attempt;
        });

        return response()->json(['success' => true, 'resumed' => false, 'data' => $this->present($attempt)], 201);
    }

    /** GET /api/courses/{slug}/modules/{i}/quiz/attempts — This learner's attempts at the module, newest first. */
    public function index(string $slug, int $moduleIndex, Request $request): JsonResponse
    {
        $training = $this->progress->findCourse($slug);
        $module = $training ? $this->progress->findModule($training, $moduleIndex) : null;
        if (!$module) {
            return response()->json(['success' => false, 'message' => 'Module not found.'], 404);
        }

        $attempts = ModuleQuizAttempt::where('student_id', $request->user()->id)
            ->where('training_module_id', $module->id)
            ->with('module.training:id,name,slug')
            ->latest('id')
            ->get()
            ->map(fn (ModuleQuizAttempt $a) => $this->summary($a));

        return response()->json(['success' => true, 'count' => $attempts->count(), 'data' => $attempts]);
    }

    /** GET /api/module-quiz/attempts/{id} — Resume (in progress) or full results (completed). */
    public function show(int $id, Request $request): JsonResponse
    {
        $attempt = ModuleQuizAttempt::where('student_id', $request->user()->id)->findOrFail($id);

        return response()->json(['success' => true, 'data' => $attempt->status === 'completed' ? $this->results($attempt, $request->user()) : $this->present($attempt)]);
    }

    /**
     * POST /api/module-quiz/attempts/{id}/submit — Grade the attempt: {"answers": {"<question_id>": "B", ...}}.
     * Letters are the displayed (shuffled) ones; unanswered questions count as wrong.
     * Idempotent: a completed attempt returns its stored result and ignores new answers.
     */
    public function submit(int $id, Request $request): JsonResponse
    {
        /** @var Student $student */
        $student = $request->user();
        $attempt = ModuleQuizAttempt::where('student_id', $student->id)->findOrFail($id);

        if ($attempt->status === 'completed') {
            return response()->json(['success' => true, 'already_completed' => true, 'data' => $this->results($attempt, $student)]);
        }

        $validated = $request->validate([
            'answers' => 'present|array', // may be empty: unanswered questions count as wrong
            'answers.*' => 'nullable|string|in:A,B,C,D,E,F,a,b,c,d,e,f',
        ]);

        $ignored = DB::transaction(function () use ($attempt, $student, $validated) {
            $attempt = ModuleQuizAttempt::lockForUpdate()->find($attempt->id);
            if ($attempt->status === 'completed') {
                return [];
            }

            $items = $attempt->items()->with('question')->get()->keyBy('training_question_id');
            $ignored = collect($validated['answers'])->keys()->reject(fn ($qid) => $items->has((int) $qid))->map(fn ($qid) => (int) $qid)->values()->all();
            $correct = 0;

            foreach ($items as $questionId => $item) {
                $letter = $validated['answers'][$questionId] ?? $validated['answers'][(string) $questionId] ?? null;
                $letter = $letter !== null && array_key_exists(strtoupper($letter), $item->options_mapping) ? strtoupper($letter) : null;
                $isCorrect = QuizOptions::isCorrect($item->question, $item->options_mapping, $letter);
                $item->update(['selected_option' => $letter, 'is_correct' => $isCorrect]);
                $correct += $isCorrect ? 1 : 0;
            }

            $score = (int) round($correct * 100 / max(1, $items->count()));
            $passed = $score >= $attempt->pass_mark;
            $attempt->update([
                'status' => 'completed',
                'correct_count' => $correct,
                'score' => $score,
                'passed' => $passed,
                'completed_at' => now(),
            ]);

            $module = $attempt->module()->with('training')->first();
            $this->webCourses->updateStudentModuleProgress($student, $module->training->slug, $module->module_index, $score, $passed);

            return $ignored;
        });

        return response()->json(['success' => true, 'already_completed' => false, 'ignored_question_ids' => $ignored, 'data' => $this->results($attempt->fresh(), $student->fresh())]);
    }

    // ------------------------------------------------------------------

    /**
     * Least-seen questions first (never-seen before seen once, and so on), random within
     * each group, so retakes rotate through the whole bank before repeating questions.
     */
    protected function selectQuestions(Student $student, Training $training, TrainingModule $module): Collection
    {
        $pool = TrainingQuestion::moduleQuiz()->where('training_module_id', $module->id)->get();
        $count = $training->module_quiz_question_count ? min($training->module_quiz_question_count, $pool->count()) : $pool->count();

        $seen = ModuleQuizAttemptItem::whereHas('attempt', fn ($q) => $q->where('student_id', $student->id)->where('training_module_id', $module->id))
            ->selectRaw('training_question_id, COUNT(*) as times_seen')
            ->groupBy('training_question_id')
            ->pluck('times_seen', 'training_question_id');

        return $pool->shuffle()
            ->sortBy(fn ($q) => (int) ($seen[$q->id] ?? 0))
            ->take($count)
            ->shuffle()
            ->values();
    }

    protected function summary(ModuleQuizAttempt $a): array
    {
        $a->loadMissing('module.training:id,name,slug');

        return [
            'id' => $a->id,
            'course' => ['id' => $a->module->training->id, 'name' => $a->module->training->name, 'slug' => $a->module->training->slug],
            'module_index' => $a->module->module_index,
            'module_title' => $a->module->title,
            'status' => $a->status,
            'total_questions' => $a->total_questions,
            'pass_mark' => $a->pass_mark,
            'score' => $a->score,
            'correct_count' => $a->correct_count,
            'passed' => $a->passed,
            'started_at' => $a->started_at?->toIso8601String(),
            'completed_at' => $a->completed_at?->toIso8601String(),
        ];
    }

    protected function present(ModuleQuizAttempt $attempt): array
    {
        $items = $attempt->items()->with('question')->orderBy('sort_order')->get();

        return $this->summary($attempt) + [
            'bank_size' => TrainingQuestion::moduleQuiz()->where('training_module_id', $attempt->training_module_id)->count(),
            'questions' => $items->map(fn (ModuleQuizAttemptItem $item) => [
                'question_id' => $item->training_question_id,
                'number' => $item->sort_order,
                'question' => $item->question->question,
                'options' => QuizOptions::display($item->question, $item->options_mapping),
            ])->values(),
            'submit_url' => "/api/module-quiz/attempts/{$attempt->id}/submit",
        ];
    }

    protected function results(ModuleQuizAttempt $attempt, Student $student): array
    {
        $attempt->loadMissing('module.training');
        $module = $attempt->module;
        $items = $attempt->items()->with('question')->orderBy('sort_order')->get();
        $next = $this->webCourses->nextModuleIndex($module->training, $module->module_index);

        return $this->summary($attempt) + [
            'module_progress' => $this->progress->moduleProgress($student, $module->training->slug, $module->module_index),
            'next_module' => $next ? [
                'module_index' => $next,
                'unlocked' => (bool) $attempt->passed,
                'lesson_url' => "/api/courses/{$module->training->slug}/modules/{$next}/lesson",
            ] : null,
            'questions' => $items->map(fn (ModuleQuizAttemptItem $item) => [
                'question_id' => $item->training_question_id,
                'number' => $item->sort_order,
                'question' => $item->question->question,
                'options' => QuizOptions::display($item->question, $item->options_mapping),
                'selected_option' => $item->selected_option,
                'correct_option' => QuizOptions::correctDisplay($item->question, $item->options_mapping),
                'is_correct' => (bool) $item->is_correct,
            ] + $item->question->feedbackFields($item->options_mapping))->values(),
        ];
    }
}
