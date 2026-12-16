<?php

namespace Tests\Feature;

use App\Models\Ambassador;
use App\Models\CertificateQuestion;
use App\Models\CertificationAttemptItem;
use App\Models\Institution;
use App\Models\InstitutionUser;
use App\Models\JobPosting;
use App\Models\LearningAssignment;
use App\Models\LearningPath;
use App\Models\ModuleQuizAttemptItem;
use App\Models\Skill;
use App\Models\Student;
use App\Models\Survey;
use App\Models\TenantDepartment;
use App\Models\Training;
use App\Models\TrainingQuestion;
use Database\Seeders\AircraftLoadControlSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;

/**
 * Documentation helper: calls every mobile endpoint once against seeded test data and writes
 * the real request/response pairs to the file in API_SAMPLE_OUT (used for
 * docs/AIXX-Mobile-API-Complete-List.docx). Skipped in normal test runs.
 *
 * Run: API_SAMPLE_OUT=storage/app/api-samples.json php artisan test --filter=ApiSampleCaptureTest
 */
class ApiSampleCaptureTest extends CareerPlatformTestCase
{
    protected array $samples = [];

    protected const SLUG = 'aircraft-load-control-level-1';

    protected function cap(string $method, string $template, string $url, array $body = [], array $headers = [], string $auth = 'Public', ?string $note = null)
    {
        $headers = $headers ?: ['Accept' => 'application/json'];
        $res = $this->json(explode('|', $method)[0], '/api/' . $url, $body, $headers);
        $this->record($method, $template, $url, $body, $res, $auth, $note);

        return $res;
    }

    protected function record(string $method, string $template, string $url, $body, $res, string $auth, ?string $note = null): void
    {
        $key = $method . ' ' . $template;
        if (isset($this->samples[$key])) {
            return;
        }
        $query = parse_url($url, PHP_URL_QUERY);
        $this->samples[$key] = [
            'method' => $method, 'path' => $template, 'auth' => $auth, 'query' => $query,
            'request' => $body, 'status' => $res->getStatusCode(), 'response' => json_decode($res->getContent(), true), 'note' => $note,
        ];
    }

    protected function passModule(array $h, int $i): void
    {
        $module = Training::where('slug', self::SLUG)->first()->modules()->where('module_index', $i)->first();
        $answers = $module->questions->mapWithKeys(fn ($q) => [(string) $q->id => $q->correct_answer])->all();
        $this->postJson('/api/courses/' . self::SLUG . "/modules/{$i}/submit-quiz", ['answers' => $answers], $h)->assertOk();
    }

    public function test_capture_all_mobile_endpoints(): void
    {
        $out = getenv('API_SAMPLE_OUT');
        if (! $out) {
            $this->markTestSkipped('Set API_SAMPLE_OUT to capture samples.');
        }
        Notification::fake();
        $this->seed(AircraftLoadControlSeeder::class);
        config(['services.maribank.webhook_secret' => 'test-secret']);
        config(['auth.learner_email_verification' => true]); // capture the email-code flow
        $slug = self::SLUG;
        $course = Training::where('slug', $slug)->first();
        $L = 'Learner';

        // ---------- 1. Auth ----------
        $this->cap('POST', 'auth/register', 'auth/register', ['full_name' => 'Kamal Perera', 'email' => 'kamal@example.com', 'password' => 'secret123', 'phone' => '0771234567', 'country' => 'Sri Lanka']);
        $otp = Student::where('email', 'kamal@example.com')->value('otp_code');
        $this->cap('POST', 'auth/resend-otp', 'auth/resend-otp', ['email' => 'kamal@example.com']);
        $otp = Student::where('email', 'kamal@example.com')->value('otp_code');
        $this->cap('POST', 'auth/verify-otp', 'auth/verify-otp', ['email' => 'kamal@example.com', 'otp' => $otp]);
        $this->cap('POST', 'auth/login', 'auth/login', ['email' => 'kamal@example.com', 'password' => 'secret123']);
        $this->cap('POST', 'auth/forgot-password', 'auth/forgot-password', ['email' => 'kamal@example.com']);
        $otp = Student::where('email', 'kamal@example.com')->value('otp_code');
        $this->cap('POST', 'auth/reset-password', 'auth/reset-password', ['email' => 'kamal@example.com', 'otp' => $otp ?: '123456', 'password' => 'newsecret123']);
        $me = Student::where('email', 'kamal@example.com')->first();
        $h = $this->bearer($me);
        $this->cap('GET', 'me', 'me', [], $h, $L);
        $this->cap('PUT', 'me', 'me', ['full_name' => 'Kamal Perera', 'phone' => '0771234567', 'country' => 'Sri Lanka'], $h, $L);
        $this->cap('PATCH', 'me/preferences', 'me/preferences', ['preferences' => ['language' => 'en', 'notifications' => true]], $h, $L);

        // ---------- 2. Courses ----------
        $lp = LearningPath::create(['name' => 'Aviation Operations', 'slug' => 'aviation-operations', 'description' => 'Airport and airline operations pathway', 'is_active' => true]);
        $lp->trainings()->attach($course->id, ['sort_order' => 1]);
        $this->cap('GET', 'courses', 'courses');
        $this->cap('GET', 'courses/{slug}', "courses/$slug");
        $this->cap('GET', 'courses/{slug}/modules/{moduleIndex}', "courses/$slug/modules/1");
        $this->cap('GET', 'learning-paths', 'learning-paths');
        $this->cap('GET', 'learning-paths/{id}', "learning-paths/{$lp->id}");
        $this->cap('GET', 'languages', 'languages');

        // ---------- 3. Curriculum ----------
        $this->cap('GET', 'courses/{slug}/curriculum', "courses/$slug/curriculum", [], $h, 'Public / Learner');
        $this->cap('GET', 'courses/{slug}/glossary', "courses/$slug/glossary");
        $base = "courses/$slug/modules/1";
        $this->cap('GET', 'courses/{slug}/modules/{moduleIndex}/lesson', "$base/lesson", [], $h, 'Public / Learner');
        $this->cap('GET', 'courses/{slug}/modules/{moduleIndex}/terminology', "$base/terminology");
        $this->cap('GET', 'courses/{slug}/modules/{moduleIndex}/scenarios', "$base/scenarios");
        $this->cap('GET', 'courses/{slug}/modules/{moduleIndex}/summary', "$base/summary");
        $checks = $this->cap('GET', 'courses/{slug}/modules/{moduleIndex}/knowledge-checks', "$base/knowledge-checks", [], $h, 'Public / Learner')->json('data.checks');
        $this->cap('POST', 'courses/{slug}/modules/{moduleIndex}/steps/{step}/complete', "$base/steps/learn/complete", [], $h, $L, 'step = learn | check | scenario | review | assess');
        $this->cap('POST', 'courses/{slug}/modules/{moduleIndex}/knowledge-checks/{checkId}/answer', "$base/knowledge-checks/{$checks[0]['id']}/answer", ['answer' => 'Many teams supply the load picture'], $h, $L);
        $this->cap('POST', 'courses/{slug}/acknowledge', "courses/$slug/acknowledge", ['accepted' => true], $h, $L);
        $qid = TrainingQuestion::first()->id;
        $this->cap('POST', 'questions/{id}/feedback', "questions/$qid/feedback", ['type' => 'unclear_question', 'comment' => 'Option C is ambiguous'], $h, $L);

        // ---------- 4. Module quiz ----------
        $qa = $this->cap('POST', 'courses/{slug}/modules/{moduleIndex}/quiz/attempts', "$base/quiz/attempts", [], $h, $L)->json('data.id');
        $this->cap('GET', 'courses/{slug}/modules/{moduleIndex}/quiz/attempts', "$base/quiz/attempts", [], $h, $L);
        $ans = ModuleQuizAttemptItem::where('module_quiz_attempt_id', $qa)->with('question')->get()
            ->mapWithKeys(fn ($i) => [(string) $i->training_question_id => array_search($i->question->correct_answer, $i->options_mapping, true)])->all();
        $this->cap('POST', 'module-quiz/attempts/{id}/submit', "module-quiz/attempts/$qa/submit", ['answers' => $ans], $h, $L);
        $this->cap('GET', 'module-quiz/attempts/{id}', "module-quiz/attempts/$qa", [], $h, $L);

        // ---------- 5. Assessments (AI knowledge certificate) ----------
        $aiCourse = Training::create(['name' => 'Free AI Knowledge Certificate', 'slug' => 'free-ai-knowledge-certificate-program', 'type' => 'courses', 'is_active' => true]);
        foreach ([['What does AI stand for?', ['Artificial Intelligence', 'Automated Input', 'Advanced Internet', 'Applied Integration']], ['Which is a machine learning task?', ['Classification', 'Printing', 'Typing', 'Scanning']]] as [$q, $opts]) {
            CertificateQuestion::create(['training_id' => $aiCourse->id, 'question' => $q, 'options' => $opts, 'correct_answer_index' => 0, 'is_active' => true]);
        }
        $moduleId = $course->modules()->where('module_index', 1)->value('id');
        $this->cap('GET', 'assessment/questions/{moduleId}', "assessment/questions/$moduleId", [], [], 'Public', 'Legacy endpoint');
        $legacy = $this->makeStudent(['full_name' => 'Legacy User']);
        $lq = $this->postJson('/api/assessment/attempts', ['training_slug' => 'free-ai-knowledge-certificate-program'], $this->bearer($legacy))->json('questions');
        $this->cap('POST', 'assessment/submit', 'assessment/submit', ['token' => $legacy->uuid, 'course_slug' => 'free-ai-knowledge-certificate-program', 'answers' => collect($lq)->mapWithKeys(fn ($q) => [(string) $q['attempt_question_id'] => array_key_first($q['options'])])->all()], [], 'Public', 'Legacy web flow: token = learner uuid, answers = {attempt_question_id: letter}');
        $this->app['auth']->forgetGuards();
        $start = $this->cap('POST', 'assessment/attempts', 'assessment/attempts', ['training_slug' => 'free-ai-knowledge-certificate-program'], $h, $L);
        $aid = $start->json('attempt_id');
        $this->cap('GET', 'assessment/attempts/{id}', "assessment/attempts/$aid", [], $h, $L);
        foreach ($start->json('questions') as $q) {
            $correct = CertificateQuestion::find($q['question_id'] ?? 0)?->options[0] ?? null;
            $letter = $correct ? array_search($correct, $q['options'], true) : array_key_first($q['options']);
            $this->cap('POST', 'assessment/attempts/{id}/answers', "assessment/attempts/$aid/answers", ['attempt_question_id' => $q['attempt_question_id'], 'selected_option' => $letter], $h, $L);
            $this->postJson("/api/assessment/attempts/$aid/answers", ['attempt_question_id' => $q['attempt_question_id'], 'selected_option' => $letter], $h);
        }
        $this->cap('POST', 'assessment/attempts/{id}/complete', "assessment/attempts/$aid/complete", [], $h, $L);
        $this->cap('GET', 'assessment/results', 'assessment/results', [], $h, $L);

        // ---------- 6. Certification ----------
        $this->cap('GET', 'courses/{slug}/assessment/blueprint', "courses/$slug/assessment/blueprint", [], $h, 'Public / Learner');
        foreach (range(1, 12) as $i) {
            $this->passModule($h, $i);
        }
        $ca = $this->cap('POST', 'courses/{slug}/certification/attempts', "courses/$slug/certification/attempts", [], $h, $L)->json('data.id');
        $cAns = CertificationAttemptItem::where('certification_attempt_id', $ca)->with('question')->get()
            ->mapWithKeys(fn ($i) => [(string) $i->training_question_id => array_search($i->question->correct_answer, $i->options_mapping, true)])->all();
        $this->cap('POST', 'certification/attempts/{id}/answers', "certification/attempts/$ca/answers", ['answers' => $cAns], $h, $L);
        $cert = $this->cap('POST', 'certification/attempts/{id}/complete', "certification/attempts/$ca/complete", [], $h, $L);
        $this->cap('GET', 'certification/attempts', 'certification/attempts', [], $h, $L);
        $this->cap('GET', 'certification/attempts/{id}', "certification/attempts/$ca", [], $h, $L);

        // ---------- 7. AIKS / 8. Surveys & certificates ----------
        $this->cap('GET', 'aiks/latest', 'aiks/latest', [], $h, $L);
        $this->cap('GET', 'aiks/history', 'aiks/history', [], $h, $L);
        Survey::create(['training_id' => $course->id, 'title' => 'Course feedback', 'questions' => [['id' => 'q1', 'type' => 'rating', 'text' => 'How useful was this course?'], ['id' => 'q2', 'type' => 'text', 'text' => 'Any comments?']], 'is_active' => true]);
        $this->cap('GET', 'survey', 'survey', [], $h, $L);
        $this->cap('POST', 'survey/{courseId}/submit', "survey/{$course->id}/submit", ['answers' => ['q1' => 5, 'q2' => 'Very clear']], $h, $L);
        $this->cap('GET', 'survey/{courseId}/status', "survey/{$course->id}/status", [], $h, $L);
        $certs = $this->cap('GET', 'certificate', 'certificate', [], $h, $L);
        $certId = $certs->json('data.0.id');
        $this->cap('GET', 'certificate/{id}', "certificate/$certId", [], $h, $L);
        $token = $cert->json('data.certificate.certificate_token') ?? $certs->json('data.0.certificate_token');
        $this->cap('GET', 'certificate/verify/{token}', "certificate/verify/$token");

        // ---------- 9. Ambassadors ----------
        $this->cap('POST', 'ambassador/enrol', 'ambassador/enrol', [], $h, $L);
        Ambassador::where('student_id', $me->id)->update(['status' => 'active']);
        $this->cap('GET', 'ambassador/me', 'ambassador/me', [], $h, $L);
        $this->cap('GET', 'ambassador/me/commissions', 'ambassador/me/commissions', [], $h, $L);
        $this->cap('GET', 'ambassador/me/referrals', 'ambassador/me/referrals', [], $h, $L);

        // ---------- 10. Study roadmap ----------
        $this->cap('GET', 'roadmap/destinations', 'roadmap/destinations');
        $this->cap('POST', 'roadmap', 'roadmap', ['destination' => 'load control', 'hours_per_week' => 6], $h, $L);
        $this->cap('GET', 'roadmap', 'roadmap', [], $h, $L);
        $this->cap('PATCH', 'roadmap/load', 'roadmap/load', ['hours_per_week' => 4], $h, $L);
        $this->cap('DELETE', 'roadmap', 'roadmap', [], $h, $L);

        // ---------- 11. Learner profile ----------
        $this->cap('GET', 'me/module-results', 'me/module-results', [], $h, $L);
        $this->cap('GET', 'me/competency-profile', 'me/competency-profile', [], $h, $L);
        $this->cap('GET', 'me/next-steps', 'me/next-steps', [], $h, $L);
        $this->cap('GET', 'me/badges', 'me/badges', [], $h, $L);

        // ---------- 12. Analytics & payments ----------
        $this->cap('POST', 'analytics/events', 'analytics/events', ['events' => [['event_name' => 'lesson_opened', 'platform' => 'android', 'payload' => ['course' => $slug, 'module' => 1], 'occurred_at' => now()->toIso8601String()]]]);
        $this->cap('POST', 'payments/webhook', 'payments/webhook', ['event_id' => 'evt_1001', 'event_type' => 'payment.succeeded', 'status' => 'paid', 'amount' => 15000, 'currency' => 'LKR', 'student_email' => 'kamal@example.com'], ['Accept' => 'application/json', 'X-Webhook-Secret' => 'test-secret'], 'Server (X-Webhook-Secret)');

        // ---------- 13. Career Phase 1 ----------
        $role = $this->dataAnalystRole();
        $this->cap('GET', 'skills', 'skills?search=sq');
        $this->cap('GET', 'job-roles', 'job-roles');
        $this->cap('GET', 'job-roles/{slug}', 'job-roles/data-analyst');
        $this->cap('PUT', 'me/career-profile', 'me/career-profile', ['headline' => 'Aspiring data analyst', 'summary' => 'Graduate interested in data.', 'location' => 'Colombo', 'employment_status' => 'graduate', 'job_title' => null], $h, $L);
        $edu = $this->cap('POST', 'me/educations', 'me/educations', ['institution_name' => 'University of Colombo', 'qualification' => 'BSc in Statistics', 'level' => 'bachelor', 'field_of_study' => 'Statistics', 'start_date' => '2020-01-15', 'end_date' => '2024-06-30'], $h, $L)->json('data.id');
        $this->cap('GET', 'me/educations', 'me/educations', [], $h, $L);
        $this->cap('PUT', 'me/educations/{id}', "me/educations/$edu", ['grade' => 'Second Upper'], $h, $L);
        $exp = $this->cap('POST', 'me/experiences', 'me/experiences', ['company' => 'ABC Holdings', 'title' => 'Data Intern', 'employment_type' => 'internship', 'start_date' => '2024-07-01', 'is_current' => true], $h, $L)->json('data.id');
        $this->cap('GET', 'me/experiences', 'me/experiences', [], $h, $L);
        $this->cap('PUT', 'me/experiences/{id}', "me/experiences/$exp", ['description' => 'Built weekly Excel reports'], $h, $L);
        $this->cap('POST', 'me/skills', 'me/skills', ['skill_id' => Skill::where('slug', 'excel')->value('id'), 'level' => 3], $h, $L, 'Send skill_id, or name to match/create a catalogue skill. level 1-5.');
        $sk = $this->postJson('/api/me/skills', ['name' => 'SQL', 'level' => 2], $h)->json('data.id');
        $this->cap('GET', 'me/skills', 'me/skills', [], $h, $L);
        $this->cap('PUT', 'me/skills/{id}', "me/skills/$sk", ['level' => 2], $h, $L);
        $goal = $this->cap('POST', 'me/career-goals', 'me/career-goals', ['job_role_id' => $role->id, 'target_date' => now()->addYear()->toDateString(), 'is_primary' => true], $h, $L)->json('data.id');
        $this->cap('GET', 'me/career-goals', 'me/career-goals', [], $h, $L);
        $this->cap('PUT', 'me/career-goals/{id}', "me/career-goals/$goal", ['notes' => 'Aim for a junior role'], $h, $L);
        $this->cap('GET', 'me/career-profile', 'me/career-profile', [], $h, $L);
        $sqlCourse = Training::create(['name' => 'SQL for Analysts', 'slug' => 'sql-analysts', 'type' => 'courses', 'is_active' => true]);
        $sqlCourse->skills()->attach(Skill::where('slug', 'sql')->value('id'), ['level' => 4]);
        $this->cap('GET', 'skills/{id}/courses', 'skills/' . Skill::where('slug', 'sql')->value('id') . '/courses');
        $this->enableAi(['summary' => 'Good Excel base; SQL is the main gap.', 'recommendations' => [['title' => 'Practise SQL daily', 'detail' => 'Solve 3 query exercises a day', 'priority' => 'high']]]);
        $gap = $this->cap('POST', 'me/skill-gap', 'me/skill-gap', ['job_role_id' => $role->id], $h, $L, 'Send job_role_id or job_posting_id. use_ai: false skips AI.')->json('data.id');
        $this->cap('GET', 'me/skill-gap', 'me/skill-gap', [], $h, $L);
        $this->cap('GET', 'me/skill-gap/{id}', "me/skill-gap/$gap", [], $h, $L);
        $this->aiPayload = ['summary' => 'Strong spreadsheet skills, early SQL.', 'strengths' => ['Excel'], 'development_areas' => ['SQL', 'Python'], 'suggested_roles' => ['Data Analyst', 'Reporting Analyst']];
        $this->cap('POST', 'me/competency-analysis', 'me/competency-analysis', [], $h, $L);
        $this->aiPayload = ['summary' => 'Two steps to a data analyst role.', 'tips' => [['step' => 1, 'tip' => 'Finish the SQL course first.']]];
        $rm = $this->cap('POST', 'me/career-roadmap', 'me/career-roadmap', ['skill_gap_analysis_id' => $gap, 'target_date' => now()->addMonths(9)->toDateString()], $h, $L)->json('data');
        $this->cap('GET', 'me/career-roadmap', 'me/career-roadmap', [], $h, $L);
        $this->cap('GET', 'me/career-roadmaps', 'me/career-roadmaps', [], $h, $L);
        $this->cap('PATCH', 'me/career-roadmap/items/{id}', "me/career-roadmap/items/{$rm['items'][0]['id']}", ['status' => 'in_progress'], $h, $L);
        $job = JobPosting::create(['title' => 'Junior Data Analyst', 'company_name' => 'Acme Lanka', 'location' => 'Colombo', 'employment_type' => 'full_time', 'description' => 'SQL and Excel reporting.', 'job_role_id' => $role->id]);
        $this->cap('GET', 'jobs', 'jobs?search=analyst');
        $this->cap('GET', 'jobs/{id}', "jobs/{$job->id}");
        $this->cap('GET', 'me/job-matches', 'me/job-matches', [], $h, $L);
        $this->cap('POST', 'jobs/{id}/save', "jobs/{$job->id}/save", [], $h, $L);
        $this->cap('GET', 'me/saved-jobs', 'me/saved-jobs', [], $h, $L);
        $this->cap('DELETE', 'jobs/{id}/save', "jobs/{$job->id}/save", [], $h, $L);

        // ---------- 14/15. Career Phase 2 ----------
        $reg = $this->cap('POST', 'institution/register', 'institution/register', ['institution_name' => 'Colombo Data Academy', 'type' => 'training_centre', 'institution_email' => 'info@cda.lk', 'phone' => '0112345678', 'city' => 'Colombo', 'website' => 'https://cda.lk', 'contact_name' => 'Nimal Silva', 'email' => 'nimal@cda.lk', 'password' => 'password123', 'password_confirmation' => 'password123']);
        $inst = Institution::firstOrFail();
        $this->cap('POST', 'institution/login', 'institution/login', ['email' => 'nimal@cda.lk', 'password' => 'password123']);
        $staff = InstitutionUser::firstOrFail();
        $ih = $this->bearer($staff);
        $I = 'Institution';
        $this->cap('GET', 'institution/me', 'institution/me', [], $ih, $I);
        $this->cap('PUT|POST', 'institution/profile', 'institution/profile', ['description' => 'Data and analytics training in Colombo.', 'address' => '12 Galle Road, Colombo 03'], $ih, $I, 'Use POST (multipart) to upload a logo.');
        $ic = $this->cap('POST', 'institution/courses', 'institution/courses', ['title' => 'Diploma in Data Analytics', 'qualification_name' => 'Diploma in Data Analytics', 'level' => 'diploma', 'description' => 'SQL, Excel and dashboards.', 'fees' => 150000, 'currency' => 'LKR', 'duration_months' => 6, 'delivery_mode' => 'hybrid', 'start_date' => now()->addMonth()->toDateString(), 'status' => 'published', 'skills' => [['name' => 'SQL', 'level' => 4], ['name' => 'Excel', 'level' => 3]]], $ih, $I)->json('data.id');
        $ic2 = $this->postJson('/api/institution/courses', ['title' => 'SQL Bootcamp', 'level' => 'certificate', 'fees' => 60000, 'duration_months' => 2, 'delivery_mode' => 'online', 'status' => 'published', 'skills' => [['name' => 'SQL', 'level' => 3]]], $ih)->json('data.id');
        $this->cap('GET', 'institution/courses', 'institution/courses', [], $ih, $I);
        $this->cap('GET', 'institution/courses/{id}', "institution/courses/$ic", [], $ih, $I);
        $this->cap('PUT', 'institution/courses/{id}', "institution/courses/$ic", ['fees' => 140000], $ih, $I);
        $inst->forceFill(['status' => 'approved'])->save();
        $this->cap('GET', 'institutions', 'institutions');
        $this->cap('GET', 'institutions/{slug}', "institutions/{$inst->slug}");
        $this->cap('GET', 'institution-courses', 'institution-courses?skill_id=' . Skill::where('slug', 'sql')->value('id'));
        $this->cap('GET', 'institution-courses/compare', "institution-courses/compare?ids[]=$ic&ids[]=$ic2");
        $this->cap('GET', 'institution-courses/{id}', "institution-courses/$ic");
        $h = $this->bearer($me);
        $app = $this->cap('POST', 'institution-courses/{id}/apply', "institution-courses/$ic/apply", ['message' => 'Keen to join the next intake', 'phone' => '0771234567'], $h, $L)->json('data.id');
        $this->cap('GET', 'me/applications', 'me/applications', [], $h, $L);
        $this->cap('GET', 'me/applications/{id}', "me/applications/$app", [], $h, $L);
        $app2 = $this->postJson("/api/institution-courses/$ic2/apply", [], $h)->json('data.id');
        $this->cap('POST', 'me/applications/{id}/withdraw', "me/applications/$app2/withdraw", [], $h, $L);
        $ih = $this->bearer($staff);
        $this->cap('GET', 'institution/applications', 'institution/applications', [], $ih, $I);
        $this->cap('GET', 'institution/applications/{id}', "institution/applications/$app", [], $ih, $I);
        $this->cap('PATCH', 'institution/applications/{id}/status', "institution/applications/$app/status", ['status' => 'accepted', 'note' => 'Welcome to the March intake'], $ih, $I, 'Flow: submitted > reviewing > accepted > enrolled (or rejected).');
        $this->patchJson("/api/institution/applications/$app/status", ['status' => 'enrolled'], $ih);
        $this->cap('POST', 'institution/applications/{id}/complete', "institution/applications/$app/complete", ['credential_id' => 'CDA-2026-001', 'issued_at' => now()->toDateString()], $ih, $I);
        $this->cap('DELETE', 'institution/courses/{id}', "institution/courses/$ic2", [], $ih, $I);
        $this->cap('POST', 'institution/logout', 'institution/logout', [], $ih, $I);
        $h = $this->bearer($me);
        $c = $this->cap('POST', 'me/certifications', 'me/certifications', ['name' => 'Google Data Analytics', 'issuer' => 'Google', 'issued_at' => '2025-01-10', 'credential_id' => 'G-12345', 'credential_url' => 'https://coursera.org/verify/G-12345'], $h, $L, 'Multipart with file (pdf/jpg/png) is also accepted.')->json('data.id');
        $this->cap('GET', 'me/certifications', 'me/certifications', [], $h, $L);
        $this->cap('PUT|POST', 'me/certifications/{id}', "me/certifications/$c", ['credential_id' => 'G-12346'], $h, $L, 'Verified qualifications cannot be edited.');
        $this->cap('GET', 'me/career-passport', 'me/career-passport', [], $h, $L);
        $share = $this->cap('POST', 'me/career-passport/share', 'me/career-passport/share', ['expires_in_days' => 30], $h, $L)->json('data');
        $this->cap('GET', 'me/career-passport/shares', 'me/career-passport/shares', [], $h, $L);
        $this->cap('GET', 'career-passport/{token}', "career-passport/{$share['token']}");
        $this->cap('DELETE', 'me/career-passport/shares/{id}', "me/career-passport/shares/{$share['id']}", [], $h, $L);

        // ---------- 16/17. Career Phase 3 ----------
        $hr = $this->makeStudent(['full_name' => 'Hema Fernando']);
        $hh = $this->bearer($hr);
        $HR = 'HR manager';
        $this->cap('POST', 'org/register', 'org/register', ['name' => 'Ocean Fisheries', 'industry' => 'Fisheries', 'size_band' => '201-1000', 'description' => 'Seafood exporter', 'departments' => ['IT', 'Marketing']], $hh, $L, 'Caller becomes HR manager.');
        $hr = $hr->fresh();
        $hh = $this->bearer($hr);
        $this->cap('GET', 'org', 'org', [], $hh, $HR);
        $this->cap('PUT', 'org', 'org', ['description' => 'Seafood exporter to EU and Japan'], $hh, $HR);
        $fin = $this->cap('POST', 'org/departments', 'org/departments', ['name' => 'Finance'], $hh, $HR)->json('data.id');
        $this->cap('GET', 'org/departments', 'org/departments', [], $hh, $HR);
        $this->cap('PUT', 'org/departments/{id}', "org/departments/$fin", ['name' => 'Finance & Accounts'], $hh, $HR);
        $it = TenantDepartment::where('tenant_id', $hr->tenant_id)->where('name', 'IT')->value('id');
        $emp = $this->makeStudent(['full_name' => 'Alice Mendis', 'email' => 'alice@example.com']);
        $inv = $this->cap('POST', 'org/invitations', 'org/invitations', ['email' => 'alice@example.com', 'full_name' => 'Alice Mendis', 'department_id' => $it, 'job_title' => 'Web Developer'], $hh, $HR)->json('data.id');
        $this->cap('GET', 'org/invitations', 'org/invitations', [], $hh, $HR);
        $csv = UploadedFile::fake()->createWithContent('staff.csv', "email,full_name,job_title,department\nbob@example.com,Bob Silva,Clerk,Finance & Accounts\nbad-email,X,,IT\n");
        $res = $this->post('/api/org/invitations/bulk', ['file' => $csv], $hh);
        $this->record('POST', 'org/invitations/bulk', 'org/invitations/bulk', ['file' => 'staff.csv (multipart). Columns: email, full_name, job_title, department'], $res, $HR);
        $bobInv = \App\Models\TenantInvitation::where('email', 'bob@example.com')->value('id');
        $eh = $this->bearer($emp);
        $this->cap('GET', 'me/org-invitations', 'me/org-invitations', [], $eh, $L);
        $this->cap('POST', 'me/org-invitations/{id}/accept', "me/org-invitations/$inv/accept", [], $eh, $L);
        $this->cap('GET', 'me/organisation', 'me/organisation', [], $eh, $L);
        $this->postJson('/api/me/skills', ['name' => 'SQL', 'level' => 2], $eh);
        $bob = $this->makeStudent(['full_name' => 'Bob Silva', 'email' => 'bob@example.com']);
        $this->cap('POST', 'me/org-invitations/{id}/decline', "me/org-invitations/$bobInv/decline", [], $this->bearer($bob), $L);
        $hh = $this->bearer($hr);
        $carolInv = $this->postJson('/api/org/invitations', ['email' => 'carol@example.com', 'department_id' => $it], $hh)->json('data.id');
        $this->cap('DELETE', 'org/invitations/{id}', "org/invitations/$carolInv", [], $hh, $HR);
        $this->cap('GET', 'org/employees', "org/employees?department_id=$it", [], $hh, $HR);
        $this->cap('GET', 'org/employees/{id}', "org/employees/{$emp->id}", [], $hh, $HR);
        $this->cap('PATCH', 'org/employees/{id}', "org/employees/{$emp->id}", ['job_title' => 'Senior Web Developer'], $hh, $HR);
        $webCourse = Training::create(['name' => 'SQL for Developers', 'slug' => 'sql-dev', 'type' => 'courses', 'is_active' => true]);
        $webCourse->skills()->attach(Skill::where('slug', 'sql')->value('id'), ['level' => 4]);
        $obj = $this->cap('POST', 'org/objectives', 'org/objectives', ['title' => 'Launch e-commerce platform', 'description' => 'Sell seafood online in 2 years', 'target_date' => now()->addYears(2)->toDateString()], $hh, $HR)->json('data.id');
        $this->enableAi(['summary' => 'Digital and data skills are needed.', 'competencies' => [
            ['department' => 'IT', 'skill' => 'Cybersecurity', 'category' => 'IT', 'required_level' => 3, 'headcount_needed' => 2, 'importance' => 'essential', 'rationale' => 'Protect online payments'],
            ['department' => 'Marketing', 'skill' => 'Digital Marketing', 'required_level' => 4, 'headcount_needed' => 1, 'importance' => 'desirable', 'rationale' => 'Reach online buyers'],
        ]]);
        $this->cap('POST', 'org/objectives/{id}/analyse', "org/objectives/$obj/analyse", [], $hh, $HR, 'AI suggests competencies (needs AI enabled).');
        $comp = $this->cap('POST', 'org/objectives/{id}/competencies', "org/objectives/$obj/competencies", ['skill_name' => 'SQL', 'department_id' => $it, 'required_level' => 4, 'headcount_needed' => 2, 'importance' => 'essential'], $hh, $HR)->json('data.id');
        $this->cap('PUT', 'org/objectives/{id}/competencies/{cid}', "org/objectives/$obj/competencies/$comp", ['headcount_needed' => 1], $hh, $HR);
        $other = $this->postJson("/api/org/objectives/$obj/competencies", ['skill_name' => 'Python', 'department_id' => $it, 'required_level' => 2, 'headcount_needed' => 1], $hh)->json('data.id');
        $this->cap('DELETE', 'org/objectives/{id}/competencies/{cid}', "org/objectives/$obj/competencies/$other", [], $hh, $HR);
        $this->cap('GET', 'org/objectives', 'org/objectives', [], $hh, $HR);
        $this->cap('GET', 'org/objectives/{id}', "org/objectives/$obj", [], $hh, $HR);
        $this->cap('PUT', 'org/objectives/{id}', "org/objectives/$obj", ['description' => 'Sell seafood online to EU buyers'], $hh, $HR);
        $this->cap('GET', 'org/objectives/{id}/gap', "org/objectives/$obj/gap", [], $hh, $HR);
        $plan = $this->cap('POST', 'org/objectives/{id}/training-plan', "org/objectives/$obj/training-plan", ['use_ai' => false], $hh, $HR)->json('data');
        $this->cap('GET', 'org/training-plans/{planId}', "org/training-plans/{$plan['id']}", [], $hh, $HR);
        $this->cap('PATCH', 'org/training-plans/{planId}/items/{itemId}', "org/training-plans/{$plan['id']}/items/{$plan['items'][0]['id']}", ['priority' => 'high', 'due_date' => now()->addMonths(3)->toDateString()], $hh, $HR, 'status: removed drops an item.');
        $this->cap('POST', 'org/training-plans/{planId}/approve', "org/training-plans/{$plan['id']}/approve", [], $hh, $HR);
        $this->aiPayload = ['summary' => 'Web developer with SQL and security basics.', 'skills' => [['name' => 'SQL', 'required_level' => 3, 'importance' => 'essential'], ['name' => 'Cybersecurity', 'required_level' => 2, 'importance' => 'desirable']]];
        $oj = $this->cap('POST', 'org/jobs', 'org/jobs', ['title' => 'Web Developer', 'description' => 'Build our online shop with Laravel and SQL.', 'location' => 'Colombo', 'employment_type' => 'full_time', 'extract_requirements' => true], $hh, $HR)->json('data.id');
        $this->cap('GET', 'org/jobs', 'org/jobs', [], $hh, $HR);
        $this->cap('GET', 'org/jobs/{id}', "org/jobs/$oj", [], $hh, $HR);
        $this->cap('PUT', 'org/jobs/{id}', "org/jobs/$oj", ['salary_min' => 150000, 'salary_max' => 220000], $hh, $HR);
        $this->cap('POST', 'org/jobs/{id}/extract-requirements', "org/jobs/$oj/extract-requirements", [], $hh, $HR);
        $this->cap('GET', 'org/dashboard', 'org/dashboard', [], $hh, $HR);
        $eh = $this->bearer($emp);
        $assign = $this->cap('GET', 'me/assignments', 'me/assignments', [], $eh, $L)->json('data.0.id');
        $this->cap('POST', 'me/assignments/{id}/acknowledge', "me/assignments/$assign/acknowledge", ['accepted' => true], $eh, $L);
        $this->cap('POST', 'me/organisation/leave', 'me/organisation/leave', [], $eh, $L);
        $hh = $this->bearer($hr);
        $this->cap('DELETE', 'org/jobs/{id}', "org/jobs/$oj", [], $hh, $HR);
        $bob2 = $this->makeStudent(['email' => 'dan@example.com']);
        $i2 = $this->postJson('/api/org/invitations', ['email' => 'dan@example.com', 'department_id' => $fin], $hh)->json('data.id');
        $this->postJson("/api/me/org-invitations/$i2/accept", [], $this->bearer($bob2));
        $hh = $this->bearer($hr);
        $this->cap('DELETE', 'org/employees/{id}', "org/employees/{$bob2->id}", [], $hh, $HR);
        $empty = $this->postJson('/api/org/departments', ['name' => 'Temp'], $hh)->json('data.id');
        $this->cap('DELETE', 'org/departments/{id}', "org/departments/$empty", [], $hh, $HR);
        $o2 = $this->postJson('/api/org/objectives', ['title' => 'Old idea'], $hh)->json('data.id');
        $this->cap('DELETE', 'org/objectives/{id}', "org/objectives/$o2", [], $hh, $HR);

        // ---------- remaining deletes ----------
        $h = $this->bearer($me);
        $this->cap('DELETE', 'me/certifications/{id}', "me/certifications/$c", [], $h, $L);
        $this->cap('DELETE', 'me/educations/{id}', "me/educations/$edu", [], $h, $L);
        $this->cap('DELETE', 'me/experiences/{id}', "me/experiences/$exp", [], $h, $L);
        $this->cap('DELETE', 'me/skills/{id}', "me/skills/$sk", [], $h, $L);
        $this->cap('DELETE', 'me/career-goals/{id}', "me/career-goals/$goal", [], $h, $L);
        $this->cap('POST', 'auth/logout', 'auth/logout', [], $h, $L);

        file_put_contents($out, json_encode(array_values($this->samples), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($this->samples);
    }
}
