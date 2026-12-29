<?php

namespace App\Support;

use App\Models\Student;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Sanctum tokens for the website, which expire. Mobile app tokens keep their existing
 * behaviour: config/sanctum.php 'expiration' stays null because it applies to every token.
 */
class WebToken
{
    /** The website sends "X-Client: web" on the auth endpoints it shares with the mobile app. */
    public static function requestedBy(Request $request): bool
    {
        return $request->header('X-Client') === 'web';
    }

    public static function forLearner(Student $student): string
    {
        return $student->createToken('web', ['*'], now()->addMinutes((int) config('auth.web_token_minutes.learner')))->plainTextToken;
    }

    public static function forAdmin(User $user): string
    {
        return $user->createToken('api-token', ['*'], now()->addMinutes((int) config('auth.web_token_minutes.admin')))->plainTextToken;
    }
}
