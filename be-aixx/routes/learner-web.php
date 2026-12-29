<?php

use App\Http\Controllers\Api\Learner\PaymentHistoryController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\CourseController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Extra learner routes for the web
|--------------------------------------------------------------------------
|
| Learner endpoints the website needs that the mobile API list does not have.
| Same rules as routes/mobile.php: Sanctum bearer token (auth:student), no cookie
| session, no CSRF (registered with the "token-api" group in bootstrap/app.php).
| Never reuse a URI from routes/mobile.php here. This file is registered before it, so that
| certificate/my-courses is matched here and not by the mobile GET certificate/{id}.
|
*/

Route::middleware('auth:student')->group(function () {
    Route::get('me/payments', [PaymentHistoryController::class, 'index']);

    // Course progress and quiz: always the signed-in learner's own record.
    Route::post('courses/{slug}/start', [CourseController::class, 'startCourse']);
    Route::get('courses/{slug}/progress', [CourseController::class, 'getProgress']);
    Route::post('courses/{slug}/modules/{moduleIndex}/submit-quiz', [CourseController::class, 'submitModuleQuiz']);

    // My Courses and enrolment.
    Route::get('certificate/my-courses', [CertificateController::class, 'getMyCourses']);
    Route::get('certificate/course-details', [CertificateController::class, 'courseDetails']);
    Route::post('certificate/enroll-course', [CertificateController::class, 'enrollCourse']);
    Route::post('certificate/unenroll-course', [CertificateController::class, 'unenrollCourse']);
});
