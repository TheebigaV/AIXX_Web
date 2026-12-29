<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Notifications\MobileOtpNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

use App\Models\CertificateQuestion;
use App\Models\CertificateAttempt;
use App\Models\CertificateAttemptQuestion;

class CertificateController extends Controller
{
    // The hardcoded questions array has been removed in favor of the dynamic database-driven system.

    /**
     * Register a candidate for the Free AI Certificate and email them a sign-in code.
     */
    public function register(Request $request)
    {
        return $this->registerCandidate($request);
    }

    /**
     * Sign in with registered email + Registration ID: emails a code, see verifyCode().
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'registration_id' => 'required|string',
            'email'           => 'required|email',
        ]);

        $candidate = Student::where('email', trim($validated['email']))->first();

        if (!$candidate || strcasecmp((string) $candidate->registration_id, trim($validated['registration_id'])) !== 0) {
            return response()->json([
                'message' => 'Invalid Login details. Please ensure your Registered Email and Registration ID match.'
            ], 401);
        }

        return $this->sendCode($candidate, false);
    }

    /**
     * Unified Register-or-Login endpoint.
     *
     * - If the email already exists → email a code.
     * - If the email is new       → validate all fields, register, then email a code.
     *
     * The portal token is only given by verifyCode().
     */
    public function registerOrLogin(Request $request)
    {
        $request->validate(['email' => 'required|email|max:255']);

        $existing = Student::where('email', trim($request->input('email')))->first();

        return $existing ? $this->sendCode($existing, false) : $this->registerCandidate($request);
    }

    /**
     * POST /api/certificate/verify-code — exchange the emailed code for the portal token.
     */
    public function verifyCode(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'otp'   => 'required|digits:6',
        ]);

        $candidate = Student::where('email', trim($validated['email']))->first();

        if (!$candidate || !$candidate->otp_code || !hash_equals((string) $candidate->otp_code, (string) $validated['otp'])) {
            throw ValidationException::withMessages(['otp' => ['Invalid or expired code.']]);
        }

        if (!$candidate->otp_expires_at || Carbon::now()->greaterThan($candidate->otp_expires_at)) {
            throw ValidationException::withMessages(['otp' => ['This code has expired. Please request a new one.']]);
        }

        $candidate->update([
            // A new token each time, so tokens handed out earlier (before codes were required) stop working.
            'uuid'           => (string) Str::uuid(),
            'otp_code'       => null,
            'otp_expires_at' => null,
            'last_login_at'  => Carbon::now(),
        ]);

        return response()->json([
            'message'         => 'Login successful!',
            'token'           => $candidate->uuid,
            'full_name'       => $candidate->full_name,
            'email'           => $candidate->email,
            'registration_id' => $candidate->registration_id,
            'last_login_at'   => $candidate->last_login_at?->toIso8601String(),
        ], 200);
    }

    private function registerCandidate(Request $request)
    {
        $validated = $request->validate([
            'full_name'            => 'required|string|max:255',
            'gender'               => 'required|string|in:Male,Female,Other',
            'company_name'         => 'required|string|max:255',
            'academic_institution' => 'required|string|max:255',
            'phone'                => 'required|string|max:50',
            'email'                => 'required|email|max:255|unique:students,email',
            'country'              => 'required|string|max:255',
        ]);

        $candidate = Student::create($validated + [
            'uuid'     => (string) Str::uuid(),
            'password' => '', // Password disabled per request
        ]);
        $candidate->update(['registration_id' => 'AIXX-REG-' . $candidate->id]);

        return $this->sendCode($candidate, true);
    }

    /** Emails a 6-digit code. The reply never holds the token or the person's details. */
    private function sendCode(Student $candidate, bool $isNew)
    {
        $candidate->update([
            'otp_code'       => (string) random_int(100000, 999999),
            'otp_expires_at' => Carbon::now()->addMinutes(10),
        ]);

        $candidate->notify(new MobileOtpNotification($candidate->otp_code, 'certificate', true));

        return response()->json([
            'message'       => 'We sent a 6-digit code to your email. It is valid for 10 minutes.',
            'requires_code' => true,
            'is_new'        => $isNew,
        ], $isNew ? 201 : 200);
    }

    /**
     * Get full candidate profile details by token (for the profile page)
     */
    public function getCandidateProfile(Request $request)
    {
        $uuid = $request->query('token');

        if (!$uuid) {
            return response()->json(['message' => 'Token parameter is missing.'], 400);
        }

        $candidate = Student::where('uuid', $uuid)->first();

        if (!$candidate) {
            return response()->json(['message' => 'Invalid or expired token.'], 404);
        }

        $freeAttempt = \App\Models\CertificateAttempt::where('student_id', $candidate->id)
            ->whereHas('training', function($q) {
                $q->where('slug', 'free-ai-knowledge-certificate-program');
            })
            ->orderByDesc('created_at')
            ->first();

        return response()->json([
            'full_name'            => $candidate->full_name,
            'email'                => $candidate->email,
            'gender'               => $candidate->gender,
            'phone'                => $candidate->phone,
            'country'              => $candidate->country,
            'company_name'         => $candidate->company_name,
            'academic_institution' => $candidate->academic_institution,
            'registration_id'      => $candidate->registration_id,
            'passed'               => $freeAttempt ? current((array) $freeAttempt->passed) : false,
            'test_score'           => $freeAttempt ? current((array) $freeAttempt->score) : null,
        ], 200);
    }

    /**
     * Get the signed-in learner's enrolled "courses" (their AI certificate registration + catalog enrollments).
     * Returns an array of courses.
     */
    public function getMyCourses(Request $request)
    {
        return response()->json($this->formatStudentCourses($request->user('student')), 200);
    }

    /**
     * GET /api/certificate/course-details?course_id=...
     * One course from the signed-in learner's list (same item format as my-courses).
     * Without course_id the first course is returned. 404 when nothing matches.
     */
    public function courseDetails(Request $request)
    {
        $courses = $this->formatStudentCourses($request->user('student'));
        $courseId = $request->query('course_id');

        $course = collect($courses)->first(fn ($c) => $courseId === null || (string) $c['course_id'] === (string) $courseId);

        if (!$course) {
            return response()->json(['message' => 'Course not found.'], 404);
        }

        return response()->json($course, 200);
    }

    /**
     * Format all courses for a candidate
     */
    protected function formatStudentCourses(Student $candidate): array
    {
        $courses = [];

        // 1. Default Free AI Knowledge Certificate
        if ($candidate->registration_id) {
            $freeAttempt = \App\Models\CertificateAttempt::where('student_id', $candidate->id)
                ->whereHas('training', function($q) {
                    $q->where('slug', 'free-ai-knowledge-certificate-program');
                })
                ->orderByDesc('created_at')
                ->first();
                
            $isPassed = $freeAttempt ? current((array) $freeAttempt->passed) : false;
            $score = $freeAttempt ? current((array) $freeAttempt->score) : null;

            $courses[] = [
                'registration_id' => $candidate->registration_id,
                'course_id'       => 'free-ai-certificate',
                'title'           => 'Free AI Knowledge Certificate',
                'description'     => 'AIXX AI Knowledge Certificate Program',
                'passed'          => $isPassed,
                'test_score'      => $score,
                'status'          => $isPassed ? 'Completed' : 'In Progress',
            ];
        }

        // 2. Custom Enrolled Courses
        if (!empty($candidate->enrolled_courses) && is_array($candidate->enrolled_courses)) {
            foreach ($candidate->enrolled_courses as $item) {
                $courses[] = [
                    'registration_id' => $candidate->registration_id,
                    'course_id'       => $item['course_id'] ?? ('course-' . rand(100, 999)),
                    'title'           => $item['title'] ?? 'Enrolled Course',
                    'description'     => $item['description'] ?? '',
                    'status'          => $item['status'] ?? 'Enrolled',
                    'enrolled_at'     => $item['enrolled_at'] ?? null,
                ];
            }
        }

        return $courses;
    }

    /**
     * Enroll the signed-in learner in a course
     */
    public function enrollCourse(Request $request)
    {
        $candidate = $request->user('student');
        $courseId = $request->input('course_id');
        $courseTitle = $request->input('title') ?: $request->input('course_title');
        $description = $request->input('description', 'AIXX Academy Professional Course');

        if (!$courseId || !$courseTitle) {
            return response()->json(['message' => 'Course details are required.'], 400);
        }

        $enrolled = $candidate->enrolled_courses ?? [];

        // Check if already enrolled
        $alreadyEnrolled = false;
        foreach ($enrolled as $c) {
            if (isset($c['course_id']) && $c['course_id'] === $courseId) {
                $alreadyEnrolled = true;
                break;
            }
        }

        if (!$alreadyEnrolled) {
            $enrolled[] = [
                'course_id'       => $courseId,
                'registration_id' => $candidate->registration_id,
                'title'           => $courseTitle,
                'description'     => $description,
                'enrolled_at'     => Carbon::now()->toIso8601String(),
                'status'          => 'Enrolled',
            ];
            $candidate->enrolled_courses = $enrolled;
            $candidate->save();
        }

        return response()->json([
            'message'          => 'Successfully enrolled in course!',
            'candidate_name'   => $candidate->full_name,
            'registration_id'  => $candidate->registration_id,
            'courses'          => $this->formatStudentCourses($candidate),
        ], 200);
    }

    /**
     * Remove / Un-enroll the signed-in learner from a course
     */
    public function unenrollCourse(Request $request)
    {
        $candidate = $request->user('student');
        $courseId = $request->input('course_id');

        if (!$courseId) {
            return response()->json(['message' => 'Course ID is required.'], 400);
        }

        $enrolled = $candidate->enrolled_courses ?? [];

        // Filter out the course to remove
        $updatedEnrolled = array_values(array_filter($enrolled, function ($item) use ($courseId) {
            return isset($item['course_id']) && $item['course_id'] !== $courseId;
        }));

        $candidate->enrolled_courses = $updatedEnrolled;
        $candidate->save();

        return response()->json([
            'message'          => 'Course removed successfully.',
            'candidate_name'   => $candidate->full_name,
            'registration_id'  => $candidate->registration_id,
            'courses'          => $this->formatStudentCourses($candidate),
        ], 200);
    }


    /**
     * Update candidate personal profile details by token
     */
    public function updateCandidateProfile(Request $request)
    {
        $uuid = $request->input('token');

        if (!$uuid) {
            return response()->json(['message' => 'Token parameter is missing.'], 400);
        }

        $candidate = Student::where('uuid', $uuid)->first();

        if (!$candidate) {
            return response()->json(['message' => 'Invalid or expired token.'], 404);
        }

        $validated = $request->validate([
            'full_name'            => 'required|string|max:255',
            'email'                => 'required|email|max:255|unique:students,email,' . $candidate->id,
            'phone'                => 'required|string|max:50',
            'country'              => 'required|string|max:255',
            'company_name'         => 'required|string|max:255',
            'academic_institution' => 'required|string|max:255',
            'gender'               => 'required|string|in:Male,Female,Other',
        ]);

        // Password reset codes go to the account's email and this page's token is also carried in links, so changing it here would let someone take over the learner's sign-in.
        if (strcasecmp($validated['email'], (string) $candidate->email) !== 0) {
            return response()->json([
                'message' => 'The email address cannot be changed here.',
                'errors' => ['email' => ['The email address cannot be changed here.']],
            ], 422);
        }
        unset($validated['email']);

        $candidate->update($validated);

        return response()->json([
            'message'              => 'Profile updated successfully.',
            'full_name'            => $candidate->fresh()->full_name,
            'email'                => $candidate->fresh()->email,
            'gender'               => $candidate->fresh()->gender,
            'phone'               => $candidate->fresh()->phone,
            'country'              => $candidate->fresh()->country,
            'company_name'         => $candidate->fresh()->company_name,
            'academic_institution' => $candidate->fresh()->academic_institution,
            'registration_id'      => $candidate->fresh()->registration_id,
        ], 200);
    }

    /**
     * Verify candidate access token
     */
    public function verifyToken(Request $request)
    {
        $uuid = $request->query('token');

        if (!$uuid) {
            return response()->json(['message' => 'Token parameter is missing.'], 400);
        }

        $candidate = Student::where('uuid', $uuid)->first();

        if (!$candidate) {
            return response()->json(['message' => 'Invalid or expired test token.'], 404);
        }

        if ($candidate->passed) {
            return response()->json([
                'message' => 'Test already completed successfully.',
                'already_passed' => true,
                'full_name' => $candidate->full_name,
                'registration_id' => $candidate->registration_id,
                'score' => $candidate->test_score,
                'passed_at' => $candidate->passed_at ? $candidate->passed_at->format('d M Y') : ''
            ], 200);
        }

        return response()->json([
            'message' => 'Token verified successfully.',
            'already_passed' => false,
            'full_name' => $candidate->full_name,
            'registration_id' => $candidate->registration_id,
        ], 200);
    }

    /**
     * Get 20 MCQ test questions (Strip correct answers for security)
     */
    public function getQuestions(Request $request)
    {
        $uuid = $request->query('token');
        // Currently, we'll assume the Free AI Course (ID: 128) if no course slug is passed. 
        // In a fully dynamic system, the token (Student) should be tied to a course, 
        // or the frontend should pass the course ID/slug.
        $courseSlug = $request->query('course_slug', 'free-ai-knowledge-certificate-program');

        if (!$uuid) {
            return response()->json(['message' => 'Token parameter is missing.'], 400);
        }

        $candidate = Student::where('uuid', $uuid)->first();

        if (!$candidate) {
            return response()->json(['message' => 'Unauthorized token.'], 403);
        }

        $training = \App\Models\Training::where('slug', $courseSlug)->first();
        if (!$training) {
             return response()->json(['message' => 'Course not found.'], 404);
        }

        // Find an incomplete attempt for this student AND course, or create one
        $attempt = CertificateAttempt::where('student_id', $candidate->id)
            ->where('training_id', $training->id)
            ->where('is_completed', false)
            ->first();

        if (!$attempt) {
            $attempt = CertificateAttempt::create([
                'student_id' => $candidate->id,
                'training_id' => $training->id,
            ]);
        }

        // Fetch existing attempt questions
        $attemptQuestions = CertificateAttemptQuestion::where('certificate_attempt_id', $attempt->id)
            ->with('question')
            ->get();

        // Check how many VALID questions exist for this attempt
        $validAttemptQuestions = $attemptQuestions->filter(function($aq) {
            return $aq->question !== null && is_array($aq->options_mapping);
        });

        // If no valid questions exist for this attempt (e.g. newly created or old orphaned attempt), generate 20 questions!
        if ($validAttemptQuestions->isEmpty()) {
            CertificateAttemptQuestion::where('certificate_attempt_id', $attempt->id)->delete();

            // Pick random questions from the bank for this SPECIFIC course
            $questions = CertificateQuestion::where('training_id', $training->id)
                ->where('is_active', true)
                ->inRandomOrder()
                ->limit(20)
                ->get();
            
            // Fallback: If training_id specific questions are empty, pick active questions from general pool
            if ($questions->isEmpty()) {
                $questions = CertificateQuestion::where('is_active', true)
                    ->inRandomOrder()
                    ->limit(20)
                    ->get();
            }

            foreach ($questions as $q) {
                $originalOptions = $q->options ?? [];
                if (empty($originalOptions) || !is_array($originalOptions)) continue;

                $indices = array_keys($originalOptions);
                shuffle($indices);

                $letters = range('A', 'Z');
                $mapping = [];
                foreach ($indices as $i => $originalIndex) {
                    $letter = $letters[$i];
                    $mapping[$letter] = $originalIndex;
                }

                CertificateAttemptQuestion::create([
                    'certificate_attempt_id' => $attempt->id,
                    'certificate_question_id' => $q->id,
                    'options_mapping' => $mapping,
                ]);
            }

            // Re-fetch attempt questions after generation
            $attemptQuestions = CertificateAttemptQuestion::where('certificate_attempt_id', $attempt->id)
                ->with('question')
                ->get();
        }

        // Return the mapped questions to the frontend
        $publicQuestions = [];
        foreach ($attemptQuestions as $aq) {
            $q = $aq->question;
            if (!$q || !isset($q->options) || !is_array($aq->options_mapping)) {
                continue;
            }
            $optionsToPresent = [];
            foreach ($aq->options_mapping as $letter => $originalIndex) {
                if (isset($q->options[$originalIndex])) {
                    $optionsToPresent[$letter] = $q->options[$originalIndex];
                }
            }

            $publicQuestions[] = [
                'id' => $aq->id, // Use the AttemptQuestion ID so we can track answers exactly
                'question' => $q->question,
                'options' => $optionsToPresent,
            ];
        }

        return response()->json([
            'questions' => $publicQuestions
        ], 200);
    }

    /**
     * Grade submitted responses and update status
     */
    public function submitTest(Request $request)
    {
        $uuid = $request->input('token');
        $answers = $request->input('answers'); // [attempt_question_id => selected_option_letter]
        $courseSlug = $request->input('course_slug', 'free-ai-knowledge-certificate-program');

        if (!$uuid) {
            return response()->json(['message' => 'Token parameter is missing.'], 400);
        }

        $candidate = Student::where('uuid', $uuid)->first();

        if (!$candidate) {
            return response()->json(['message' => 'Invalid or unauthorized candidate token.'], 403);
        }

        $training = \App\Models\Training::where('slug', $courseSlug)->first();
        if (!$training) {
             return response()->json(['message' => 'Course not found.'], 404);
        }

        $attempt = CertificateAttempt::where('student_id', $candidate->id)
            ->where('training_id', $training->id)
            ->where('is_completed', false)
            ->first();

        if (!$attempt) {
            return response()->json(['message' => 'No active attempt found.'], 404);
        }

        $attemptQuestions = CertificateAttemptQuestion::where('certificate_attempt_id', $attempt->id)->with('question')->get();
        $totalQuestions = $attemptQuestions->count();

        if ($totalQuestions === 0) {
            return response()->json(['message' => 'No questions found for this attempt.'], 400);
        }

        $correctCount = 0;

        foreach ($attemptQuestions as $aq) {
            $submittedLetter = $answers[$aq->id] ?? null;
            $isCorrect = false;
            $q = $aq->question;

            if ($q && $submittedLetter && is_array($aq->options_mapping) && isset($aq->options_mapping[$submittedLetter])) {
                $mappedOriginalIndex = $aq->options_mapping[$submittedLetter];
                if ($mappedOriginalIndex === $q->correct_answer_index) {
                    $isCorrect = true;
                    $correctCount++;
                }
            }

            $aq->update([
                'selected_option_key' => $submittedLetter,
                'is_correct' => $isCorrect,
            ]);
        }

        $percentageScore = round(($correctCount / $totalQuestions) * 100);
        $hasPassed = ($percentageScore >= 80);

        // Complete the attempt
        $attempt->update([
            'is_completed' => true,
            'score' => $percentageScore,
            'passed' => $hasPassed,
            'completed_at' => Carbon::now(),
        ]);

        // Record is maintained in CertificateAttempt, so we don't need to save to Student table.

        // Include the actual questions and answers mapped out so the frontend can display the results UI
        $resultsDetails = [];
        $questionBreakdown = [];
        foreach ($attemptQuestions as $aq) {
            $q = $aq->question;
            if (!$q || !is_array($aq->options_mapping)) {
                continue;
            }
            
            $optionsToPresent = [];
            foreach ($aq->options_mapping as $letter => $originalIndex) {
                if (isset($q->options[$originalIndex])) {
                    $optionsToPresent[$letter] = $q->options[$originalIndex];
                }
            }

            // Find the correct letter for this attempt
            $correctLetter = null;
            foreach ($aq->options_mapping as $letter => $originalIndex) {
                if ($originalIndex === $q->correct_answer_index) {
                    $correctLetter = $letter;
                    break;
                }
            }

            $selectedOptionText = null;
            if ($aq->selected_option_key && isset($aq->options_mapping[$aq->selected_option_key])) {
                $mappedIdx = $aq->options_mapping[$aq->selected_option_key];
                $selectedOptionText = $q->options[$mappedIdx] ?? $aq->selected_option_key;
            }

            $resultsDetails[] = [
                'question' => $q->question,
                'options' => $optionsToPresent,
                'selected_option' => $aq->selected_option_key,
                'correct_option' => $correctLetter,
                'is_correct' => (bool)$aq->is_correct,
                'explanation' => $q->explanation
            ];

            $questionBreakdown[] = [
                'question_id' => $q->id,
                'question_text' => $q->question,
                'selected_option' => $selectedOptionText,
                'is_correct' => (bool)$aq->is_correct,
                'consequence_text' => $aq->is_correct ? null : ($q->explanation ?? 'Cost/Consequence: Incorrect choice selected.')
            ];
        }

        return response()->json([
            'success' => true,
            'passed' => $hasPassed,
            'score' => $percentageScore,
            'correct_count' => $correctCount,
            'total_questions' => $totalQuestions,
            'full_name' => $candidate->full_name,
            'passed_at' => $candidate->passed_at ? $candidate->passed_at->format('d M Y') : Carbon::now()->format('d M Y'),
            'results_details' => $resultsDetails,
            'question_breakdown' => $questionBreakdown
        ], 200);
    }
}
