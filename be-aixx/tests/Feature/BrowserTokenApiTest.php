<?php

namespace Tests\Feature;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Tests\TestCase;

/**
 * The web frontend calls the learner (mobile) API from the browser with a bearer token.
 * Those requests come from a SANCTUM_STATEFUL_DOMAINS origin, so if the routes went through
 * Sanctum's stateful middleware they would get a cookie session and a CSRF check (419).
 * Laravel skips the CSRF check itself while running tests, so these tests assert on the
 * middleware and the session/XSRF cookie instead.
 */
class BrowserTokenApiTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = ['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/signin', 'Accept' => 'application/json'];

    private function student(): Student
    {
        return Student::create([
            'uuid' => (string) Str::uuid(),
            'registration_id' => 'AIXX-ALM-' . random_int(1000, 9999),
            'full_name' => 'Jane Doe',
            'email' => Str::random(8) . '@example.com',
            'password' => bcrypt('secret123'),
            'email_verified_at' => now(),
        ]);
    }

    public function test_learner_routes_do_not_use_stateful_cookie_middleware(): void
    {
        $routes = Route::getRoutes();
        foreach ([['POST', 'api/auth/login'], ['GET', 'api/me'], ['PUT', 'api/me'], ['POST', 'api/institution/login'], ['POST', 'api/org/register']] as [$method, $uri]) {
            $route = $routes->match(\Illuminate\Http\Request::create('/' . $uri, $method));
            $this->assertNotContains(EnsureFrontendRequestsAreStateful::class, app('router')->gatherRouteMiddleware($route), "$method $uri");
        }

        // The admin / cookie-session API keeps the stateful middleware.
        $admin = $routes->match(\Illuminate\Http\Request::create('/api/admin/trainings', 'GET'));
        $this->assertContains(EnsureFrontendRequestsAreStateful::class, app('router')->gatherRouteMiddleware($admin));
    }

    public function test_browser_login_and_learner_actions_work_with_bearer_token_and_no_session_cookie(): void
    {
        $student = $this->student();

        $login = $this->postJson('/api/auth/login', ['email' => $student->email, 'password' => 'secret123'], self::BROWSER)
            ->assertOk();
        $this->assertNull($login->getCookie('XSRF-TOKEN', false), 'learner login must not start a cookie session');

        $headers = self::BROWSER + ['Authorization' => 'Bearer ' . $login->json('token')];
        $this->getJson('/api/me', $headers)->assertOk();
        $this->putJson('/api/me', ['full_name' => 'Jane Smith'], $headers)->assertOk()->assertJsonPath('profile.full_name', 'Jane Smith');
        $this->postJson('/api/auth/logout', [], $headers)->assertOk();
    }

    public function test_admin_api_from_browser_still_gets_session_and_csrf_cookie(): void
    {
        $this->getJson('/api/admin/trainings', self::BROWSER)->assertUnauthorized()->assertCookie('XSRF-TOKEN');
    }

    public function test_learner_routes_reject_browser_requests_without_bearer_token(): void
    {
        $this->getJson('/api/me', self::BROWSER)->assertUnauthorized();
    }
}
