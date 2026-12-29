<?php

namespace App\Http\Middleware;

use App\Models\Student;
use App\Models\User;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Temporarily blocks repeated wrong sign-in / code attempts: auth.limit:<type>,<account>.
 *
 * - login: wrong passwords, per account + IP (so nobody can lock another person out).
 * - otp:   wrong codes, per account across all IPs. Verify and reset check the same 6-digit
 *          code, so both routes share one counter, and asking for a new code does not reset it.
 * - send:  every request that emails a code or reset link, per account. Form errors (nothing sent)
 *          only count towards the per-IP limit.
 *
 * Each type also has a wider per-IP limit against trying many accounts. Correct sign-ins and
 * ordinary validation errors are not counted. <account> is "student" (default) or "user" (admin).
 */
class LimitAuthAttempts
{
    /** [attempts per account, attempts per IP, window in seconds] */
    private const LIMITS = [
        'login' => [5, 100, 300],
        'otp' => [5, 100, 900],
        'send' => [5, 100, 900],
    ];

    public function __construct(private RateLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next, string $type, string $account = 'student'): Response
    {
        [$perAccount, $perIp, $window] = self::LIMITS[$type];

        $prefix = "auth-limit:{$type}:{$account}:";
        $accountKey = $prefix . $this->accountId($request, $account) . ($type === 'login' ? '|' . $request->ip() : '');
        $limits = [$accountKey => $perAccount, $prefix . 'ip:' . $request->ip() => $perIp];

        foreach ($limits as $key => $max) {
            if ($this->limiter->tooManyAttempts($key, $max)) {
                return $this->blocked($key);
            }
        }

        // Count before running the request, so parallel guesses cannot slip past the limit.
        foreach ($limits as $key => $max) {
            if ($this->limiter->hit($key, $window) > $max) {
                return $this->blocked($key);
            }
        }

        $response = $next($request);

        if ($type === 'send') {
            if (($response->exception ?? null) instanceof ValidationException) {
                $this->limiter->decrement($accountKey, $window);
            }
        } elseif (! $this->isWrongAttempt($response, $type)) {
            foreach (array_keys($limits) as $key) {
                $this->limiter->decrement($key, $window);
            }
            if ($response->isSuccessful()) {
                $this->limiter->clear($accountKey);
            }
        }

        return $response;
    }

    /** The account's id when it exists, so different spellings the database treats as equal share one counter. */
    private function accountId(Request $request, string $account): string
    {
        $email = $request->input('email');
        if (! is_string($email) || $email === '') {
            return 'none';
        }

        $model = $account === 'user' ? User::class : Student::class;
        $id = $model::where('email', $email)->value('id');

        return $id ? "id:{$id}" : 'email:' . sha1(Str::lower($email));
    }

    /** Wrong password or code, as opposed to e.g. a new password that is too short. */
    private function isWrongAttempt(Response $response, string $type): bool
    {
        if ($response->getStatusCode() === 400) {
            return true; // admin reset link: invalid token
        }

        $exception = $response->exception ?? null;

        return $exception instanceof ValidationException
            && array_key_exists($type === 'otp' ? 'otp' : 'email', $exception->errors());
    }

    private function blocked(string $key): Response
    {
        $seconds = max(1, $this->limiter->availableIn($key));
        $minutes = (int) ceil($seconds / 60);

        return response()->json([
            'message' => "Too many attempts. Please try again in {$minutes} " . Str::plural('minute', $minutes) . '.',
            'retry_after' => $seconds,
        ], 429, ['Retry-After' => $seconds]);
    }
}
