<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Learner/mobile routes authenticate with Sanctum bearer tokens only, so they use the
            // "token-api" group: no cookie session and no CSRF check, even for browser requests from
            // a SANCTUM_STATEFUL_DOMAINS origin (e.g. the web frontend on localhost:3000).
            // learner-web.php (extra endpoints for the web) comes first: mobile.php has GET certificate/{id},
            // which would otherwise catch GET certificate/my-courses.
            Route::middleware('token-api')->prefix('api')->group(base_path('routes/learner-web.php'));
            Route::middleware('token-api')->prefix('api')->group(base_path('routes/mobile.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // admin.can:<permission> — admin areas that need a specific permission (see App\Support\AdminPermissions).
        $middleware->alias([
            'admin.can' => \App\Http\Middleware\EnsureAdminPermission::class,
            // auth.limit:<login|otp|send>,<student|user> — blocks repeated wrong sign-in / code attempts.
            'auth.limit' => \App\Http\Middleware\LimitAuthAttempts::class,
        ]);

        // Same as the "api" group minus Sanctum's EnsureFrontendRequestsAreStateful (session + CSRF).
        // Without a session, auth:student / auth:institution can only resolve a user from the bearer
        // token, never from an admin's web session cookie in the same browser.
        $middleware->group('token-api', [
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'api/login', 'api/forgot-password', 'api/reset-password', 'api/inquiries', 'api/submit-contact-form', 'api/admin/*', 'api/certificate/*', 'api/student/*'
        ]);
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {

    })->create();
