<?php

use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\CertificateRegistrationController;
use App\Http\Controllers\Admin\StudentController as AdminStudentController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\InquiryController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\SetupPermissionsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\TrainingController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\Admin\TenantController;
use App\Http\Controllers\Admin\AmbassadorController as AdminAmbassadorController;
use App\Http\Controllers\Admin\CourseCmsController;
use App\Http\Controllers\Admin\ContributorController;
use App\Http\Controllers\Admin\CertificateController as AdminCertificateController;
use App\Http\Controllers\Admin\PaymentController as AdminPaymentController;
use App\Http\Controllers\Admin\AnalyticsController as AdminAnalyticsController;
use App\Http\Controllers\Admin\CurriculumContentController;
use App\Http\Controllers\Admin\LearningAssignmentController;
use App\Http\Controllers\Admin\QuestionQualityController;
use App\Http\Controllers\Admin\ModuleCreatorController;
use App\Http\Controllers\Admin\QuestionReviewController;
use App\Http\Controllers\Admin\ContentDraftController;
use App\Http\Controllers\Admin\ProjectController as AdminProjectController;
use App\Support\AdminPermissions;




Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/setup-permissions', [SetupPermissionsController::class, 'setup'])->middleware('auth:sanctum');
Route::get('/setup-permissions-now', [SetupPermissionsController::class, 'setupNoAuth']);

Route::get('/banners/latest', [BannerController::class, 'latestPublic']);

Route::middleware('guest')->group(function () {
    Route::post('/forgot-password', [AuthController::class, 'forgot']);
    Route::post('/reset-password', [AuthController::class, 'reset']);
});
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/profile', [ProfileController::class, 'getProfile']);
    Route::put('/profile', [ProfileController::class, 'updateProfile']);
    // Get Role Permissions
    Route::get('roles/{role}/permissions', [RoleController::class, 'permissions']);
    // Give Role Permission
    Route::post('roles/{role}/permissions/{permission}/give', [RoleController::class, 'givePermission']);
    // Revoke Role Permission
    Route::post('roles/{role}/permissions/{permission}/revoke', [RoleController::class, 'revokePermission']);


    Route::prefix('admin')->group(function () {

        Route::get('dashboard/metrics', [DashboardController::class, 'metrics']);

        Route::get('inquiries/all', [InquiryController::class, 'all']);
        Route::apiResource('inquiries', InquiryController::class)->only(['index', 'show', 'destroy']);
        Route::post('inquiries/{inquiry}/reply', [InquiryController::class, 'sendReply']);

        // Roles & Permissions
        Route::get('roles/all', [RoleController::class, 'all']);
        Route::apiResource('roles', RoleController::class);
        Route::get('permissions', [RoleController::class, 'getAllPermissions']);
        // Users
        Route::apiResource('users', UserController::class);
        Route::get('users/all', [UserController::class, 'all']);
        // Banners
        Route::get('banners/all', [BannerController::class, 'all']);
        Route::apiResource('banners', BannerController::class);
        // Categories (Services)
        Route::get('categories/all', [CategoryController::class, 'all']);
        Route::apiResource('categories', CategoryController::class);

        // Products
        Route::get('products/all', [ProductController::class, 'all']);
        Route::delete('products/{productId}/images/{imageId}', [ProductController::class, 'destroyImage'])->whereNumber(['productId', 'imageId']);
        Route::apiResource('products', ProductController::class);

        // Projects
        Route::get('projects/all', [AdminProjectController::class, 'all']);
        Route::delete('projects/{projectId}/images/{imageId}', [AdminProjectController::class, 'destroyImage'])->whereNumber(['projectId', 'imageId']);
        Route::apiResource('projects', AdminProjectController::class);

        // Trainings
        Route::get('trainings/all', [TrainingController::class, 'all']);
        Route::apiResource('trainings', TrainingController::class);

        // Training Modules
        Route::apiResource('training-modules', \App\Http\Controllers\Admin\TrainingModuleController::class);

        // Certificate Questions
        Route::apiResource('certificate-questions', \App\Http\Controllers\Admin\CertificateQuestionController::class);

        // Customers
        Route::apiResource('customers', CustomerController::class);

        // Settings
        Route::get('settings', [SettingController::class, 'index']);
        Route::post('settings', [SettingController::class, 'update']);

        // Certificate Registrations
        Route::apiResource('certificate-registrations', CertificateRegistrationController::class)->only(['index', 'destroy']);

        // Students (public sign-up / sign-in)
        Route::apiResource('students', AdminStudentController::class)->only(['index', 'destroy'])
            ->middleware('admin.can:' . AdminPermissions::STUDENTS);

        // Tenants (Enterprise / B2B mobile learners)
        Route::middleware('admin.can:' . AdminPermissions::TENANTS)->group(function () {
        Route::get('tenants', [TenantController::class, 'index']);
        Route::post('tenants', [TenantController::class, 'store']);
        Route::get('tenants/{id}/dashboard', [TenantController::class, 'dashboard']);
        Route::get('tenants/{id}/departments', [TenantController::class, 'departments']);
        Route::patch('tenants/{id}/target', [TenantController::class, 'setTarget']);
        Route::get('tenants/{id}/recommended-actions', [TenantController::class, 'recommendedActions']);
        });

        // Ambassadors (Commercial & Payouts) — admin management
        Route::middleware('admin.can:' . AdminPermissions::AMBASSADORS)->group(function () {
        Route::get('ambassadors', [AdminAmbassadorController::class, 'index']);
        Route::patch('ambassadors/{id}/status', [AdminAmbassadorController::class, 'updateStatus']);
        Route::patch('ambassadors/{id}/commission', [AdminAmbassadorController::class, 'updateCommission']);
        Route::post('ambassadors/{id}/payout', [AdminAmbassadorController::class, 'payout']);
        });

        // Course CMS — question library
        Route::middleware('admin.can:' . AdminPermissions::QUESTION_LIBRARY)->group(function () {
        Route::get('course-cms/questions', [CourseCmsController::class, 'questions']);
        Route::patch('course-cms/questions/{id}/status', [CourseCmsController::class, 'updateQuestionStatus']);
        });

        // Contributors
        Route::middleware('admin.can:' . AdminPermissions::CONTRIBUTORS)->group(function () {
        Route::get('contributors', [ContributorController::class, 'index']);
        Route::get('contributors/{id}', [ContributorController::class, 'show']);
        });

        // Certificates: list, manual issue, revoke
        Route::middleware('admin.can:' . AdminPermissions::CERTIFICATES)->group(function () {
        Route::get('certificates', [AdminCertificateController::class, 'index']);
        Route::post('certificate/issue', [AdminCertificateController::class, 'issue']);
        Route::patch('certificate/{id}/revoke', [AdminCertificateController::class, 'revoke']);
        });

        // Enterprise learning assignments + manager report
        Route::middleware('admin.can:' . AdminPermissions::LEARNING_ASSIGNMENTS)->group(function () {
        Route::get('learning-assignments', [LearningAssignmentController::class, 'index']);
        Route::post('learning-assignments', [LearningAssignmentController::class, 'store']);
        Route::get('learning-assignments/{id}', [LearningAssignmentController::class, 'show'])->whereNumber('id');
        Route::put('learning-assignments/{id}', [LearningAssignmentController::class, 'update'])->whereNumber('id');
        Route::delete('learning-assignments/{id}', [LearningAssignmentController::class, 'destroy'])->whereNumber('id');
        Route::get('learning-assignments/{id}/report', [LearningAssignmentController::class, 'report'])->whereNumber('id');
        });

        // Structured curriculum content, certification blueprint and question quality
        Route::get('trainings/{id}/blueprint', [CurriculumContentController::class, 'showBlueprint'])->whereNumber('id');
        Route::put('trainings/{id}/blueprint', [CurriculumContentController::class, 'updateBlueprint'])->whereNumber('id');
        Route::get('trainings/{id}/module-quiz-settings', [CurriculumContentController::class, 'showModuleQuizSettings'])->whereNumber('id');
        Route::put('trainings/{id}/module-quiz-settings', [CurriculumContentController::class, 'updateModuleQuizSettings'])->whereNumber('id');
        Route::get('trainings/{id}/certification-attempt-grants', [CurriculumContentController::class, 'attemptGrants'])->whereNumber('id');
        Route::post('trainings/{id}/certification-attempt-grants', [CurriculumContentController::class, 'grantAttempts'])->whereNumber('id');
        Route::get('trainings/{id}/course-profile', [CurriculumContentController::class, 'showCourseProfile'])->whereNumber('id');
        Route::put('trainings/{id}/course-profile', [CurriculumContentController::class, 'updateCourseProfile'])->whereNumber('id');
        Route::get('trainings/{id}/question-analytics', [QuestionQualityController::class, 'analytics'])->whereNumber('id');
        Route::get('training-modules/{id}/content', [CurriculumContentController::class, 'showModuleContent'])->whereNumber('id');
        Route::put('training-modules/{id}/content', [CurriculumContentController::class, 'updateModuleContent'])->whereNumber('id');
        Route::post('training-modules/{id}/scenarios/{number}/image', [CurriculumContentController::class, 'uploadScenarioImage'])->whereNumber(['id', 'number']);
        Route::get('question-feedback', [QuestionQualityController::class, 'feedback']);
        Route::patch('question-feedback/{id}', [QuestionQualityController::class, 'updateFeedback'])->whereNumber('id');

        // Module Creator: AI-assisted drafts, provider control, review workflow and content release
        Route::get('module-creator/capabilities', [ModuleCreatorController::class, 'capabilities']);
        Route::post('training-modules/{id}/ai-generate', [ModuleCreatorController::class, 'generate'])->whereNumber('id');
        Route::get('ai/generation-runs', [ModuleCreatorController::class, 'runs']);
        Route::get('ai/generation-runs/{id}', [ModuleCreatorController::class, 'run'])->whereNumber('id');
        Route::get('ai/providers', [ModuleCreatorController::class, 'providers']);
        Route::put('ai/providers/{name}', [ModuleCreatorController::class, 'updateProvider'])->where('name', '[a-z0-9_-]+');
        Route::get('ai/usage', [ModuleCreatorController::class, 'usage']);
        Route::get('question-review', [QuestionReviewController::class, 'index']);
        Route::post('question-review/bulk', [QuestionReviewController::class, 'bulk']);
        Route::get('training-questions/{id}', [QuestionReviewController::class, 'show'])->whereNumber('id');
        Route::put('training-questions/{id}', [QuestionReviewController::class, 'update'])->whereNumber('id');
        Route::post('training-questions/{id}/review', [QuestionReviewController::class, 'review'])->whereNumber('id');
        Route::post('training-questions/{id}/publish', [QuestionReviewController::class, 'publish'])->whereNumber('id');
        Route::post('training-questions/{id}/archive', [QuestionReviewController::class, 'archive'])->whereNumber('id');
        Route::post('training-questions/{id}/new-version', [QuestionReviewController::class, 'newVersion'])->whereNumber('id');
        Route::post('training-modules/{id}/ai-generate-content', [ContentDraftController::class, 'generate'])->whereNumber('id');
        Route::get('content-drafts', [ContentDraftController::class, 'index']);
        Route::get('content-drafts/{id}', [ContentDraftController::class, 'show'])->whereNumber('id');
        Route::put('content-drafts/{id}', [ContentDraftController::class, 'update'])->whereNumber('id');
        Route::post('content-drafts/{id}/review', [ContentDraftController::class, 'review'])->whereNumber('id');
        Route::post('content-drafts/{id}/publish', [ContentDraftController::class, 'publish'])->whereNumber('id');
        Route::post('training-modules/{id}/publish-approved', [QuestionReviewController::class, 'publishApproved'])->whereNumber('id');

        // Payments reconciliation
        // Institutions (career platform phase 2): approve before their courses go public
        Route::middleware('admin.can:' . AdminPermissions::INSTITUTIONS)->group(function () {
        Route::get('institutions', [\App\Http\Controllers\Admin\InstitutionAdminController::class, 'index']);
        Route::patch('institutions/{id}/status', [\App\Http\Controllers\Admin\InstitutionAdminController::class, 'updateStatus'])->whereNumber('id');
        });

        Route::get('payments', [AdminPaymentController::class, 'index'])->middleware('admin.can:' . AdminPermissions::PAYMENTS);

        // Analytics
        Route::get('analytics/funnel', [AdminAnalyticsController::class, 'funnel'])->middleware('admin.can:' . AdminPermissions::ANALYTICS);
    });
});



// Public Routes (Accessible by both guests and authenticated users)
Route::get('banners/all', [\App\Http\Controllers\Guest\BannerController::class, 'all']);
Route::get('banners', [\App\Http\Controllers\Guest\BannerController::class,'index']);
Route::get('banners/{id}', [\App\Http\Controllers\Guest\BannerController::class, 'show'])->whereNumber('id');
Route::get('categories/{slug}/by-slug', [\App\Http\Controllers\Guest\CategoryController::class, 'show']);
Route::get('categories/all', [\App\Http\Controllers\Guest\CategoryController::class, 'all']);
Route::get('categories', [\App\Http\Controllers\Guest\CategoryController::class,'index']);
Route::get('categories/{id}', [\App\Http\Controllers\Guest\CategoryController::class, 'showById'])->whereNumber('id');
// Projects (public)
Route::get('projects', [\App\Http\Controllers\Guest\ProjectController::class, 'index']);
Route::get('projects/all', [\App\Http\Controllers\Guest\ProjectController::class, 'all']);
Route::get('projects/random/{count}', [\App\Http\Controllers\Guest\ProjectController::class, 'getRandom'])->whereNumber('count');
Route::get('projects/{slug}/by-slug', [\App\Http\Controllers\Guest\ProjectController::class, 'show']);
Route::get('projects/{id}', [\App\Http\Controllers\Guest\ProjectController::class, 'showById'])->whereNumber('id');
Route::get('trainings/all', [\App\Http\Controllers\Guest\TrainingController::class, 'all']);
Route::get('courses', [CourseController::class, 'index']);
Route::get('courses/hub', [CourseController::class, 'hub']);
Route::get('courses/{slug}', [CourseController::class, 'show']);
Route::get('courses/{slug}/contents', [CourseController::class, 'contents']);
Route::get('courses/{slug}/modules/{moduleIndex}', [CourseController::class, 'getModule']);
Route::post('courses/{slug}/modules/{moduleIndex}/submit-quiz', [CourseController::class, 'submitModuleQuiz']);
Route::post('courses/{slug}/start', [CourseController::class, 'startCourse']);
Route::get('courses/{slug}/progress', [CourseController::class, 'getProgress']);
Route::get('trainings', [\App\Http\Controllers\Guest\TrainingController::class, 'index']);
Route::get('trainings/{slug}/modules', [\App\Http\Controllers\Guest\TrainingController::class, 'getModules']);
Route::post('inquiries', [\App\Http\Controllers\Guest\InquiryController::class, 'store']);
Route::post('submit-contact-form', [\App\Http\Controllers\Guest\InquiryController::class, 'submitContact']);
Route::get('products', [App\Http\Controllers\Api\ProductController::class, 'index']);
Route::get('products/all', [App\Http\Controllers\Api\ProductController::class, 'all']);
Route::get('products/random/{count}', [App\Http\Controllers\Api\ProductController::class, 'random'])->whereNumber('count');
Route::get('products/{slug}/by-slug', [App\Http\Controllers\Api\ProductController::class, 'show']);
Route::get('settings', [\App\Http\Controllers\SettingController::class, 'index']);

// Student auth (public sign-up / sign-in)
Route::post('student/register', [\App\Http\Controllers\Api\StudentController::class, 'register']);
Route::post('student/login', [\App\Http\Controllers\Api\StudentController::class, 'login']);
Route::get('student/verify-token', [\App\Http\Controllers\Api\StudentController::class, 'verifyToken']);

// Free AI Knowledge Certificate Routes
Route::post('certificate/register', [\App\Http\Controllers\Api\CertificateController::class, 'register']);
Route::post('certificate/login', [\App\Http\Controllers\Api\CertificateController::class, 'login']);
Route::post('certificate/register-or-login', [\App\Http\Controllers\Api\CertificateController::class, 'registerOrLogin']);
Route::get('certificate/verify-token', [\App\Http\Controllers\Api\CertificateController::class, 'verifyToken']);
Route::get('certificate/questions', [\App\Http\Controllers\Api\CertificateController::class, 'getQuestions']);
Route::post('certificate/submit-test', [\App\Http\Controllers\Api\CertificateController::class, 'submitTest']);
Route::get('certificate/profile', [\App\Http\Controllers\Api\CertificateController::class, 'getCandidateProfile']);
Route::put('certificate/profile', [\App\Http\Controllers\Api\CertificateController::class, 'updateCandidateProfile']);
Route::get('certificate/my-courses', [\App\Http\Controllers\Api\CertificateController::class, 'getMyCourses']);
Route::get('certificate/course-details', [\App\Http\Controllers\Api\CertificateController::class, 'courseDetails']);
Route::post('certificate/enroll-course', [\App\Http\Controllers\Api\CertificateController::class, 'enrollCourse']);
Route::post('certificate/unenroll-course', [\App\Http\Controllers\Api\CertificateController::class, 'unenrollCourse']);




