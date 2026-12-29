<?php

use App\Http\Controllers\Api\Mobile\AiksController;
use App\Http\Controllers\Api\Mobile\AmbassadorController;
use App\Http\Controllers\Api\Mobile\AnalyticsController;
use App\Http\Controllers\Api\Mobile\AssessmentController;
use App\Http\Controllers\Api\Mobile\AssignmentController;
use App\Http\Controllers\Api\Mobile\CertificationController;
use App\Http\Controllers\Api\Mobile\CurriculumController;
use App\Http\Controllers\Api\Mobile\LearnerProfileController;
use App\Http\Controllers\Api\Mobile\LearningContentController;
use App\Http\Controllers\Api\Mobile\ModuleQuizController;
use App\Http\Controllers\Api\Mobile\AuthController;
use App\Http\Controllers\Api\Mobile\CertificateController;
use App\Http\Controllers\Api\Mobile\CourseController;
use App\Http\Controllers\Api\Mobile\PaymentWebhookController;
use App\Http\Controllers\Api\Mobile\RoadmapController;
use App\Http\Controllers\Api\Mobile\SurveyController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile App API Routes
|--------------------------------------------------------------------------
|
| Routes consumed exclusively by the AIXX mobile app, as defined in the
| mobile API list. All endpoints share the same underlying data/business
| logic as the web app — these controllers wrap the same models, just
| authenticated via Sanctum bearer tokens instead of the web's query
| token / session flow. Admin-only endpoints are intentionally NOT here;
| they live in routes/api.php under the existing admin group.
|
*/

// 1. Authentication & Profile
Route::post('auth/register', [AuthController::class, 'register']);
Route::post('auth/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('auth.limit:otp');
Route::post('auth/resend-otp', [AuthController::class, 'resendOtp'])->middleware('auth.limit:send');
Route::post('auth/login', [AuthController::class, 'login'])->middleware('auth.limit:login');
Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('auth.limit:send');
Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('auth.limit:otp');

// 5. Certificates — public verification (no auth required)
Route::get('certificate/verify/{token}', [CertificateController::class, 'verify']);

// 8. Webhooks — server-to-server, no user auth
Route::post('payments/webhook', [PaymentWebhookController::class, 'handle']);

// 7. Analytics — works for both guests and authenticated users
Route::post('analytics/events', [AnalyticsController::class, 'ingest']);

// 3. Assessments — Legacy endpoints reuse the existing token-based web flow
Route::post('assessment/submit', [AssessmentController::class, 'legacySubmit']);
Route::get('assessment/questions/{moduleId}', [AssessmentController::class, 'legacyModuleQuestions']);

// 2. Courses & Learning Paths — public catalog browsing.
// Note: routes/api.php already exposes GET courses and courses/{slug} publicly,
// and both delegate to the exact same WebCourseController methods as these do,
// so whichever route object matches first, the response is identical.
Route::get('courses', [CourseController::class, 'index']);
Route::get('courses/{slug}', [CourseController::class, 'show']);
// Overrides the routes/api.php definition (mobile.php is registered last) to clean question/option text.
Route::get('courses/{slug}/modules/{moduleIndex}', [CourseController::class, 'getModule'])->whereNumber('moduleIndex');
Route::get('learning-paths', [CourseController::class, 'learningPaths']);
Route::get('learning-paths/{id}', [CourseController::class, 'showLearningPath']);

// 9. Roadmaps — destinations are browsable without login
Route::get('roadmap/destinations', [RoadmapController::class, 'destinations']);

// 10. Structured curriculum (Learn → Check → Scenario → Review → Assess) — content is public;
// learner state (steps, answered checks, acknowledgement) is added when a bearer token is sent.
Route::get('languages', [LearningContentController::class, 'languages']);
Route::get('courses/{slug}/curriculum', [CurriculumController::class, 'curriculum']);
Route::get('courses/{slug}/glossary', [CurriculumController::class, 'glossary']);
Route::get('courses/{slug}/assessment/blueprint', [CertificationController::class, 'blueprint']);
Route::prefix('courses/{slug}/modules/{moduleIndex}')->whereNumber('moduleIndex')->group(function () {
    Route::get('lesson', [CurriculumController::class, 'lesson']);
    Route::get('terminology', [CurriculumController::class, 'terminology']);
    Route::get('scenarios', [CurriculumController::class, 'scenarios']);
    Route::get('summary', [CurriculumController::class, 'summary']);
    Route::get('knowledge-checks', [CurriculumController::class, 'knowledgeChecks']);
});

Route::middleware('auth:student')->group(function () {
    // 1. Authentication & Profile
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::put('me', [AuthController::class, 'updateProfile']);
    Route::patch('me/preferences', [AuthController::class, 'updatePreferences']);
    Route::get('me/module-results', [CourseController::class, 'moduleResults']);

    // 3. Assessments
    Route::post('assessment/attempts', [AssessmentController::class, 'start']);
    Route::get('assessment/attempts/{id}', [AssessmentController::class, 'resume']);
    Route::post('assessment/attempts/{id}/answers', [AssessmentController::class, 'submitAnswer']);
    Route::post('assessment/attempts/{id}/complete', [AssessmentController::class, 'complete']);
    Route::get('assessment/results', [AssessmentController::class, 'results']);

    // 4. AIKS (AI Knowledge Scale)
    Route::get('aiks/latest', [AiksController::class, 'latest']);
    Route::get('aiks/history', [AiksController::class, 'history']);

    // 5. Surveys & Certificates
    Route::get('survey', [SurveyController::class, 'index']);
    Route::post('survey/{courseId}/submit', [SurveyController::class, 'submit']);
    Route::get('survey/{courseId}/status', [SurveyController::class, 'status']);
    Route::get('certificate', [CertificateController::class, 'index']);
    Route::get('certificate/{id}', [CertificateController::class, 'show']);

    // 6. Ambassadors (Commercial & Payouts) — self-service only, admin actions live on the web side
    Route::post('ambassador/enrol', [AmbassadorController::class, 'enrol']);
    Route::get('ambassador/me', [AmbassadorController::class, 'me']);
    Route::get('ambassador/me/commissions', [AmbassadorController::class, 'commissions']);
    Route::get('ambassador/me/referrals', [AmbassadorController::class, 'referrals']);

    // 9. Roadmaps — destination + study-load (hours/week) pacing
    Route::get('roadmap', [RoadmapController::class, 'show']);
    Route::post('roadmap', [RoadmapController::class, 'store']);
    Route::patch('roadmap/load', [RoadmapController::class, 'updateLoad']);
    Route::delete('roadmap', [RoadmapController::class, 'destroy']);

    // 10. Structured curriculum — learner actions
    Route::post('courses/{slug}/acknowledge', [CurriculumController::class, 'acknowledge']);
    Route::post('courses/{slug}/modules/{moduleIndex}/knowledge-checks/{checkId}/answer', [CurriculumController::class, 'answerKnowledgeCheck'])
        ->whereNumber(['moduleIndex', 'checkId']);
    Route::post('courses/{slug}/modules/{moduleIndex}/steps/{step}/complete', [CurriculumController::class, 'completeStep'])
        ->whereNumber('moduleIndex');
    Route::post('questions/{id}/feedback', [LearningContentController::class, 'questionFeedback'])->whereNumber('id');

    // 10b. Module quiz attempts — a subset of the module bank per attempt, least-seen questions first
    Route::post('courses/{slug}/modules/{moduleIndex}/quiz/attempts', [ModuleQuizController::class, 'start'])->whereNumber('moduleIndex');
    Route::get('courses/{slug}/modules/{moduleIndex}/quiz/attempts', [ModuleQuizController::class, 'index'])->whereNumber('moduleIndex');
    Route::get('module-quiz/attempts/{id}', [ModuleQuizController::class, 'show'])->whereNumber('id');
    Route::post('module-quiz/attempts/{id}/submit', [ModuleQuizController::class, 'submit'])->whereNumber('id');

    // 11. Certification assessment (blueprint-driven, topic-balanced)
    Route::post('courses/{slug}/certification/attempts', [CertificationController::class, 'start']);
    Route::get('certification/attempts', [CertificationController::class, 'index']);
    Route::get('certification/attempts/{id}', [CertificationController::class, 'show'])->whereNumber('id');
    Route::post('certification/attempts/{id}/answers', [CertificationController::class, 'answer'])->whereNumber('id');
    Route::post('certification/attempts/{id}/complete', [CertificationController::class, 'complete'])->whereNumber('id');

    // 12. Learner profile, progression and enterprise assignments
    Route::get('me/competency-profile', [LearnerProfileController::class, 'competencyProfile']);
    Route::get('me/next-steps', [LearnerProfileController::class, 'nextSteps']);
    Route::get('me/badges', [LearnerProfileController::class, 'badges']);
    Route::get('me/career-passport', [LearnerProfileController::class, 'careerPassport']);
    Route::get('me/assignments', [AssignmentController::class, 'index']);
    Route::post('me/assignments/{id}/acknowledge', [AssignmentController::class, 'acknowledge'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| Career platform — Phase 1 (individual career development),
| Phase 2 (training institutions) and Phase 3 (organisation workforce)
|--------------------------------------------------------------------------
*/

use App\Http\Controllers\Api\Mobile\Career\ApplicationController as CareerApplicationController;
use App\Http\Controllers\Api\Mobile\Career\CareerPassportController;
use App\Http\Controllers\Api\Mobile\Career\CareerProfileController;
use App\Http\Controllers\Api\Mobile\Career\CareerRoadmapController;
use App\Http\Controllers\Api\Mobile\Career\CatalogueController;
use App\Http\Controllers\Api\Mobile\Career\InstitutionDirectoryController;
use App\Http\Controllers\Api\Mobile\Career\JobController;
use App\Http\Controllers\Api\Mobile\Career\QualificationController;
use App\Http\Controllers\Api\Mobile\Career\SkillGapController;
use App\Http\Controllers\Api\Mobile\Institution\InstitutionApplicationController;
use App\Http\Controllers\Api\Mobile\Institution\InstitutionAuthController;
use App\Http\Controllers\Api\Mobile\Institution\InstitutionCourseController;
use App\Http\Controllers\Api\Mobile\Organisation\EmployeeController;
use App\Http\Controllers\Api\Mobile\Organisation\MembershipController;
use App\Http\Controllers\Api\Mobile\Organisation\ObjectiveController;
use App\Http\Controllers\Api\Mobile\Organisation\OrganisationController;
use App\Http\Controllers\Api\Mobile\Organisation\OrgJobController;

// Public catalogues, job board, institution directory and shared passports
Route::get('skills', [CatalogueController::class, 'skills']);
Route::get('skills/{id}/courses', [CatalogueController::class, 'skillCourses'])->whereNumber('id');
Route::get('job-roles', [CatalogueController::class, 'jobRoles']);
Route::get('job-roles/{slug}', [CatalogueController::class, 'jobRole']);
Route::get('jobs', [JobController::class, 'index']);
Route::get('jobs/{id}', [JobController::class, 'show'])->whereNumber('id');
Route::get('institutions', [InstitutionDirectoryController::class, 'index']);
Route::get('institutions/{slug}', [InstitutionDirectoryController::class, 'show']);
Route::get('institution-courses', [InstitutionDirectoryController::class, 'courses']);
Route::get('institution-courses/compare', [InstitutionDirectoryController::class, 'compare']);
Route::get('institution-courses/{id}', [InstitutionDirectoryController::class, 'course'])->whereNumber('id');
Route::get('career-passport/{token}', [CareerPassportController::class, 'publicView']);

Route::middleware('auth:student')->group(function () {
    // Phase 1 — career profile
    Route::get('me/career-profile', [CareerProfileController::class, 'show']);
    Route::put('me/career-profile', [CareerProfileController::class, 'update']);
    Route::get('me/educations', [CareerProfileController::class, 'educations']);
    Route::post('me/educations', [CareerProfileController::class, 'storeEducation']);
    Route::put('me/educations/{id}', [CareerProfileController::class, 'updateEducation'])->whereNumber('id');
    Route::delete('me/educations/{id}', [CareerProfileController::class, 'destroyEducation'])->whereNumber('id');
    Route::get('me/experiences', [CareerProfileController::class, 'experiences']);
    Route::post('me/experiences', [CareerProfileController::class, 'storeExperience']);
    Route::put('me/experiences/{id}', [CareerProfileController::class, 'updateExperience'])->whereNumber('id');
    Route::delete('me/experiences/{id}', [CareerProfileController::class, 'destroyExperience'])->whereNumber('id');
    Route::get('me/skills', [CareerProfileController::class, 'skills']);
    Route::post('me/skills', [CareerProfileController::class, 'storeSkill']);
    Route::put('me/skills/{id}', [CareerProfileController::class, 'updateSkill'])->whereNumber('id');
    Route::delete('me/skills/{id}', [CareerProfileController::class, 'destroySkill'])->whereNumber('id');
    Route::get('me/career-goals', [CareerProfileController::class, 'goals']);
    Route::post('me/career-goals', [CareerProfileController::class, 'storeGoal']);
    Route::put('me/career-goals/{id}', [CareerProfileController::class, 'updateGoal'])->whereNumber('id');
    Route::delete('me/career-goals/{id}', [CareerProfileController::class, 'destroyGoal'])->whereNumber('id');
    Route::get('me/certifications', [QualificationController::class, 'index']);
    Route::post('me/certifications', [QualificationController::class, 'store']);
    Route::match(['put', 'post'], 'me/certifications/{id}', [QualificationController::class, 'update'])->whereNumber('id');
    Route::delete('me/certifications/{id}', [QualificationController::class, 'destroy'])->whereNumber('id');

    // Phase 1 — skill gap, competency analysis, career roadmap, jobs
    Route::post('me/skill-gap', [SkillGapController::class, 'store']);
    Route::get('me/skill-gap', [SkillGapController::class, 'index']);
    Route::get('me/skill-gap/{id}', [SkillGapController::class, 'show'])->whereNumber('id');
    Route::post('me/competency-analysis', [SkillGapController::class, 'competency']);
    Route::post('me/career-roadmap', [CareerRoadmapController::class, 'store']);
    Route::get('me/career-roadmap', [CareerRoadmapController::class, 'show']);
    Route::get('me/career-roadmaps', [CareerRoadmapController::class, 'index']);
    Route::patch('me/career-roadmap/items/{id}', [CareerRoadmapController::class, 'updateItem'])->whereNumber('id');
    Route::get('me/job-matches', [JobController::class, 'matches']);
    Route::get('me/saved-jobs', [JobController::class, 'saved']);
    Route::post('jobs/{id}/save', [JobController::class, 'save'])->whereNumber('id');
    Route::delete('jobs/{id}/save', [JobController::class, 'unsave'])->whereNumber('id');

    // Phase 2 — applications and Career Passport sharing
    Route::post('institution-courses/{id}/apply', [CareerApplicationController::class, 'apply'])->whereNumber('id');
    Route::get('me/applications', [CareerApplicationController::class, 'index']);
    Route::get('me/applications/{id}', [CareerApplicationController::class, 'show'])->whereNumber('id');
    Route::post('me/applications/{id}/withdraw', [CareerApplicationController::class, 'withdraw'])->whereNumber('id');
    Route::post('me/career-passport/share', [CareerPassportController::class, 'share']);
    Route::get('me/career-passport/shares', [CareerPassportController::class, 'shares']);
    Route::delete('me/career-passport/shares/{id}', [CareerPassportController::class, 'revoke'])->whereNumber('id');

    // Phase 3 — employee side
    Route::get('me/org-invitations', [MembershipController::class, 'invitations']);
    Route::post('me/org-invitations/{id}/accept', [MembershipController::class, 'accept'])->whereNumber('id');
    Route::post('me/org-invitations/{id}/decline', [MembershipController::class, 'decline'])->whereNumber('id');
    Route::get('me/organisation', [MembershipController::class, 'show']);
    Route::post('me/organisation/leave', [MembershipController::class, 'leave']);

    // Phase 3 — HR manager (organisation-scoped; register is open to any learner without an organisation)
    Route::post('org/register', [OrganisationController::class, 'register']);
    Route::get('org', [OrganisationController::class, 'show']);
    Route::put('org', [OrganisationController::class, 'update']);
    Route::get('org/dashboard', [OrganisationController::class, 'dashboard']);
    Route::get('org/departments', [OrganisationController::class, 'departments']);
    Route::post('org/departments', [OrganisationController::class, 'storeDepartment']);
    Route::put('org/departments/{id}', [OrganisationController::class, 'updateDepartment'])->whereNumber('id');
    Route::delete('org/departments/{id}', [OrganisationController::class, 'destroyDepartment'])->whereNumber('id');
    Route::get('org/employees', [EmployeeController::class, 'index']);
    Route::get('org/employees/{id}', [EmployeeController::class, 'show'])->whereNumber('id');
    Route::patch('org/employees/{id}', [EmployeeController::class, 'update'])->whereNumber('id');
    Route::delete('org/employees/{id}', [EmployeeController::class, 'destroy'])->whereNumber('id');
    Route::get('org/invitations', [EmployeeController::class, 'invitations']);
    Route::post('org/invitations', [EmployeeController::class, 'invite']);
    Route::post('org/invitations/bulk', [EmployeeController::class, 'bulkInvite']);
    Route::delete('org/invitations/{id}', [EmployeeController::class, 'revoke'])->whereNumber('id');
    Route::get('org/objectives', [ObjectiveController::class, 'index']);
    Route::post('org/objectives', [ObjectiveController::class, 'store']);
    Route::get('org/objectives/{id}', [ObjectiveController::class, 'show'])->whereNumber('id');
    Route::put('org/objectives/{id}', [ObjectiveController::class, 'update'])->whereNumber('id');
    Route::delete('org/objectives/{id}', [ObjectiveController::class, 'destroy'])->whereNumber('id');
    Route::post('org/objectives/{id}/analyse', [ObjectiveController::class, 'analyse'])->whereNumber('id');
    Route::post('org/objectives/{id}/competencies', [ObjectiveController::class, 'storeCompetency'])->whereNumber('id');
    Route::put('org/objectives/{id}/competencies/{competencyId}', [ObjectiveController::class, 'updateCompetency'])->whereNumber(['id', 'competencyId']);
    Route::delete('org/objectives/{id}/competencies/{competencyId}', [ObjectiveController::class, 'destroyCompetency'])->whereNumber(['id', 'competencyId']);
    Route::get('org/objectives/{id}/gap', [ObjectiveController::class, 'gap'])->whereNumber('id');
    Route::post('org/objectives/{id}/training-plan', [ObjectiveController::class, 'generatePlan'])->whereNumber('id');
    Route::get('org/training-plans/{planId}', [ObjectiveController::class, 'plan'])->whereNumber('planId');
    Route::patch('org/training-plans/{planId}/items/{itemId}', [ObjectiveController::class, 'updatePlanItem'])->whereNumber(['planId', 'itemId']);
    Route::post('org/training-plans/{planId}/approve', [ObjectiveController::class, 'approvePlan'])->whereNumber('planId');
    Route::get('org/jobs', [OrgJobController::class, 'index']);
    Route::post('org/jobs', [OrgJobController::class, 'store']);
    Route::get('org/jobs/{id}', [OrgJobController::class, 'show'])->whereNumber('id');
    Route::put('org/jobs/{id}', [OrgJobController::class, 'update'])->whereNumber('id');
    Route::delete('org/jobs/{id}', [OrgJobController::class, 'destroy'])->whereNumber('id');
    Route::post('org/jobs/{id}/extract-requirements', [OrgJobController::class, 'extract'])->whereNumber('id');
});

// Phase 2 — institution accounts (separate Sanctum guard; learner tokens are rejected here)
Route::post('institution/register', [InstitutionAuthController::class, 'register']);
Route::post('institution/login', [InstitutionAuthController::class, 'login']);
Route::middleware('auth:institution')->prefix('institution')->group(function () {
    Route::post('logout', [InstitutionAuthController::class, 'logout']);
    Route::get('me', [InstitutionAuthController::class, 'me']);
    Route::match(['put', 'post'], 'profile', [InstitutionAuthController::class, 'updateProfile']);
    Route::get('courses', [InstitutionCourseController::class, 'index']);
    Route::post('courses', [InstitutionCourseController::class, 'store']);
    Route::get('courses/{id}', [InstitutionCourseController::class, 'show'])->whereNumber('id');
    Route::put('courses/{id}', [InstitutionCourseController::class, 'update'])->whereNumber('id');
    Route::delete('courses/{id}', [InstitutionCourseController::class, 'destroy'])->whereNumber('id');
    Route::get('applications', [InstitutionApplicationController::class, 'index']);
    Route::get('applications/{id}', [InstitutionApplicationController::class, 'show'])->whereNumber('id');
    Route::patch('applications/{id}/status', [InstitutionApplicationController::class, 'updateStatus'])->whereNumber('id');
    Route::post('applications/{id}/complete', [InstitutionApplicationController::class, 'complete'])->whereNumber('id');
});
