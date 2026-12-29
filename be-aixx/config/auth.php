<?php

return [
    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'sanctum' => [
            'driver' => 'sanctum',
            'provider' => 'users',
        ],
        'institution' => [
            'driver' => 'sanctum',
            'provider' => 'institution_users',
        ],

        'student' => [
            'driver' => 'sanctum',
            'provider' => 'students',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', App\Models\User::class),
        ],
        'students' => [
            'driver' => 'eloquent',
            'model' => App\Models\Student::class,
        ],

        'institution_users' => [
            'driver' => 'eloquent',
            'model' => App\Models\InstitutionUser::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    | Learner (students) sign-up email verification. When true, /api/auth/register
    | emails a 6-digit code and learners must verify before they can log in.
    | When false, no code is sent: register returns a token straight away and
    | login does not require a verified email. Turn on once SMTP is configured.
    */
    'learner_email_verification' => (bool) env('LEARNER_EMAIL_VERIFICATION', false),

    /*
    | How long website sign-in tokens last, in minutes. Mobile app tokens are not
    | affected (config/sanctum.php 'expiration' would apply to every token).
    */
    'web_token_minutes' => [
        'learner' => (int) env('WEB_LEARNER_TOKEN_MINUTES', 60 * 24 * 7),
        'admin' => (int) env('WEB_ADMIN_TOKEN_MINUTES', 60 * 24),
    ],
];
