<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\Training;
use App\Models\User;
use App\Notifications\MobileOtpNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class WebAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function student(array $attrs = []): Student
    {
        return Student::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'registration_id' => 'AIXX-ALM-' . Str::random(8),
            'full_name' => 'Jane Doe',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('secret123'),
            'email_verified_at' => now(),
        ], $attrs));
    }

    private function bearer(string $token): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer ' . $token];
    }

    private function login(Student $student, string $password, array $headers = [])
    {
        return $this->postJson('/api/auth/login', ['email' => $student->email, 'password' => $password], $headers);
    }

    // ── Attempt limits ───────────────────────────────────────────

    public function test_repeated_wrong_passwords_are_blocked_then_allowed_again(): void
    {
        $student = $this->student();
        foreach (range(1, 5) as $i) {
            $this->login($student, 'wrong')->assertStatus(422);
        }

        $this->login($student, 'secret123')->assertStatus(429)->assertHeader('Retry-After')->assertJsonStructure(['message', 'retry_after']);
        $this->login($this->student(), 'secret123')->assertOk();

        $this->travel(6)->minutes();
        $this->login($student, 'secret123')->assertOk();
    }

    public function test_correct_logins_are_not_counted_and_reset_the_counter(): void
    {
        $student = $this->student();
        foreach (range(1, 8) as $i) {
            $this->login($student, 'secret123')->assertOk();
        }
        foreach (range(1, 2) as $round) {
            foreach (range(1, 4) as $i) {
                $this->login($student, 'wrong')->assertStatus(422);
            }
            $this->login($student, 'secret123')->assertOk();
        }
    }

    public function test_login_block_does_not_lock_out_another_ip(): void
    {
        $student = $this->student();
        foreach (range(1, 6) as $i) {
            $this->login($student, 'wrong');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9']);
        $this->login($student, 'secret123')->assertOk();
    }

    public function test_admin_and_legacy_student_login_are_limited(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret123')]);
        $student = $this->student();
        foreach (['/api/login' => $user->email, '/api/student/login' => $student->email] as $url => $email) {
            foreach (range(1, 5) as $i) {
                $this->postJson($url, ['email' => $email, 'password' => 'wrong'])->assertStatus(422);
            }
            $this->postJson($url, ['email' => $email, 'password' => 'secret123'])->assertStatus(429);
        }
    }

    public function test_wrong_codes_share_one_limit_across_verify_reset_and_ips(): void
    {
        Notification::fake();
        $student = $this->student(['otp_code' => '123456', 'otp_expires_at' => now()->addMinutes(10)]);
        $wrong = ['email' => $student->email, 'otp' => '000000', 'password' => 'newsecret1'];

        foreach (range(1, 5) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$i"]);
            $this->postJson($i % 2 ? '/api/auth/verify-otp' : '/api/auth/reset-password', $wrong)->assertStatus(422);
        }

        // Blocked even with the right code, and a new code does not reset the count.
        $this->postJson('/api/auth/reset-password', ['otp' => '123456'] + $wrong)->assertStatus(429);
        $this->postJson('/api/auth/forgot-password', ['email' => $student->email])->assertOk();
        $this->postJson('/api/auth/verify-otp', ['email' => $student->email, 'otp' => $student->fresh()->otp_code])->assertStatus(429);
    }

    public function test_a_short_new_password_does_not_use_up_code_attempts(): void
    {
        $student = $this->student(['otp_code' => '123456', 'otp_expires_at' => now()->addMinutes(10)]);
        $body = ['email' => $student->email, 'otp' => '123456'];
        foreach (range(1, 7) as $i) {
            $this->postJson('/api/auth/reset-password', $body + ['password' => 'short'])->assertStatus(422);
        }
        $this->postJson('/api/auth/reset-password', $body + ['password' => 'newsecret1'])->assertOk();
    }

    public function test_code_emails_are_limited_without_revealing_accounts(): void
    {
        Notification::fake();
        foreach ([$this->student()->email, 'nobody@example.com'] as $email) {
            foreach (range(1, 5) as $i) {
                $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertOk();
            }
            $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertStatus(429);
        }
    }

    public function test_admin_password_reset_works_and_wrong_tokens_are_limited(): void
    {
        $user = User::factory()->create();
        $body = ['email' => $user->email, 'password' => 'newsecret1', 'password_confirmation' => 'newsecret1'];

        $this->postJson('/api/reset-password', $body + ['token' => Password::createToken($user)])->assertOk();
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/reset-password', $body + ['token' => 'wrong'])->assertStatus(400);
        }
        $this->postJson('/api/reset-password', $body + ['token' => 'wrong'])->assertStatus(429);
    }

    // ── Course progress and quiz ─────────────────────────────────

    public function test_progress_and_quiz_need_a_signed_in_learner(): void
    {
        $student = $this->student();
        $before = $student->fresh()->enrolled_courses;

        foreach ([$student->registration_id, $student->uuid] as $id) {
            $body = ['registration_id' => $id, 'token' => $id, 'answers' => ['101' => 'B']];
            $this->getJson("/api/courses/ai-foundation/progress?registration_id=$id&token=$id")->assertUnauthorized();
            $this->postJson('/api/courses/ai-foundation/start', $body)->assertUnauthorized();
            $this->postJson('/api/courses/ai-foundation/modules/1/submit-quiz', $body, ['X-Student-Token' => $id])->assertUnauthorized();
        }
        $this->assertSame($before, $student->fresh()->enrolled_courses);

        // An admin token is not a learner.
        $admin = User::factory()->create()->createToken('api-token')->plainTextToken;
        $this->getJson('/api/courses/ai-foundation/progress', $this->bearer($admin))->assertUnauthorized();
    }

    public function test_learner_only_reaches_their_own_record(): void
    {
        $me = $this->student();
        $other = $this->student();
        $headers = $this->bearer($me->createToken('mobile')->plainTextToken);
        $url = '/api/courses/ai-foundation';

        $this->postJson("$url/start", [], $headers)->assertOk();
        $this->getJson("$url/progress", $headers)->assertOk()->assertJsonPath('registration_id', $me->registration_id)->assertJsonPath('progress.status', 'In Progress');
        $this->getJson("$url/progress?registration_id={$me->registration_id}", $headers)->assertOk();

        $this->getJson("$url/progress?registration_id={$other->registration_id}", $headers)->assertForbidden();
        $this->postJson("$url/start", ['token' => $other->uuid], $headers)->assertForbidden();
        $this->postJson("$url/modules/1/submit-quiz", ['registration_id' => $other->registration_id, 'answers' => ['101' => 'B']], $headers)->assertForbidden();
        $this->assertNull($other->fresh()->enrolled_courses);
    }

    public function test_public_course_pages_do_not_leak_progress_by_id(): void
    {
        Training::create(['name' => 'Real Course', 'slug' => 'real-course', 'type' => 'courses']);
        $student = $this->student(['enrolled_courses' => [[
            'course_id' => 'real-course', 'status' => 'In Progress', 'progress_percentage' => 20, 'modules_progress' => [1 => ['score' => 90, 'passed' => true]],
        ]]]);

        foreach (["registration_id={$student->registration_id}", "token={$student->uuid}"] as $query) {
            $this->getJson("/api/courses/real-course?$query")->assertOk()->assertJsonPath('data.student_progress', null);
            $this->getJson("/api/courses/real-course/contents?$query")->assertOk()->assertJsonPath('course.completed_modules_count', 0);
        }

        $headers = $this->bearer($student->createToken('web')->plainTextToken);
        $this->getJson('/api/courses/real-course', $headers)->assertJsonPath('data.student_progress.progress_percentage', 20);
        $this->getJson('/api/courses/real-course/contents', $headers)->assertJsonPath('course.completed_modules_count', 1);
    }

    // ── My Courses and enrolment ─────────────────────────────────

    public function test_my_courses_and_enrolment_use_the_signed_in_learner_only(): void
    {
        $me = $this->student();
        $other = $this->student();
        $theirs = ['registration_id' => $other->registration_id, 'token' => $other->uuid, 'course_id' => 'sql-101', 'course_title' => 'SQL'];

        $this->getJson("/api/certificate/my-courses?registration_id={$other->registration_id}")->assertUnauthorized();
        $this->postJson('/api/certificate/enroll-course', $theirs)->assertUnauthorized();
        $this->postJson('/api/certificate/unenroll-course', $theirs)->assertUnauthorized();

        // Signed in, someone else's ID in the request is ignored.
        $headers = $this->bearer($me->createToken('web')->plainTextToken);
        $this->postJson('/api/certificate/enroll-course', $theirs, $headers)->assertOk()->assertJsonPath('registration_id', $me->registration_id);
        $this->assertNull($other->fresh()->enrolled_courses);
        $this->getJson("/api/certificate/my-courses?registration_id={$other->registration_id}", $headers)
            ->assertOk()->assertJsonCount(2)->assertJsonPath('1.course_id', 'sql-101')->assertJsonPath('1.registration_id', $me->registration_id);
        $this->postJson('/api/certificate/unenroll-course', ['course_id' => 'sql-101'], $headers)->assertOk()->assertJsonCount(1, 'courses');
    }

    public function test_certificate_user_without_a_password_can_set_one_and_sign_in(): void
    {
        Notification::fake();
        config(['auth.learner_email_verification' => true]);
        $student = $this->student(['password' => '', 'email_verified_at' => null]);

        $this->postJson('/api/auth/forgot-password', ['email' => $student->email])->assertOk();
        $this->postJson('/api/auth/reset-password', ['email' => $student->email, 'otp' => $student->fresh()->otp_code, 'password' => 'newsecret1'])->assertOk();
        $token = $this->login($student, 'newsecret1')->assertOk()->json('token');
        $this->getJson('/api/certificate/my-courses', $this->bearer($token))->assertOk()->assertJsonPath('0.course_id', 'free-ai-certificate');
    }

    public function test_certificate_portal_needs_the_emailed_code(): void
    {
        Notification::fake();
        $student = $this->student(['registration_id' => 'AIXX-REG-900', 'password' => '']);
        $oldToken = $student->uuid;

        // An ID or email alone gives nothing away.
        $this->postJson('/api/certificate/login', ['registration_id' => 'AIXX-REG-900'])->assertStatus(422);
        $this->postJson('/api/certificate/login', ['registration_id' => 'AIXX-REG-1', 'email' => $student->email])->assertUnauthorized();
        Notification::assertNothingSent();

        foreach ([['login', ['registration_id' => 'aixx-reg-900', 'email' => $student->email]], ['register-or-login', ['email' => $student->email]]] as [$path, $body]) {
            $response = $this->postJson("/api/certificate/{$path}", $body)->assertOk()->assertJsonPath('requires_code', true);
            $this->assertSame(['message', 'requires_code', 'is_new'], array_keys($response->json()));
        }
        Notification::assertSentTo($student, MobileOtpNotification::class, fn ($n) => str_contains(implode(' ', $n->toMail($student)->introLines), 'certificate portal on the AIXX website'));

        $code = $student->fresh()->otp_code;
        $this->postJson('/api/certificate/verify-code', ['email' => $student->email, 'otp' => $code === '111111' ? '222222' : '111111'])->assertStatus(422);
        $token = $this->postJson('/api/certificate/verify-code', ['email' => $student->email, 'otp' => $code])
            ->assertOk()->assertJsonPath('registration_id', 'AIXX-REG-900')->json('token');

        $this->getJson("/api/certificate/profile?token={$token}")->assertOk();
        $this->getJson("/api/certificate/profile?token={$oldToken}")->assertNotFound();
        $this->postJson('/api/certificate/verify-code', ['email' => $student->email, 'otp' => $code])->assertStatus(422); // single use
    }

    public function test_new_certificate_candidate_registers_then_enters_the_code(): void
    {
        Notification::fake();
        $body = ['full_name' => 'New Person', 'gender' => 'Other', 'company_name' => 'A', 'academic_institution' => 'B', 'phone' => '1', 'country' => 'SG'];

        // Form errors do not use up the code emails.
        foreach (range(1, 6) as $i) {
            $this->postJson('/api/certificate/register-or-login', ['email' => 'new@example.com'])->assertStatus(422);
        }
        $this->postJson('/api/certificate/register-or-login', $body + ['email' => 'new@example.com'])
            ->assertCreated()->assertJsonPath('is_new', true)->assertJsonMissingPath('token')->assertJsonMissingPath('uuid');
        $this->postJson('/api/certificate/register', $body + ['email' => 'other@example.com'])
            ->assertCreated()->assertJsonMissingPath('uuid');

        $student = Student::where('email', 'new@example.com')->first();
        $this->postJson('/api/certificate/verify-code', ['email' => $student->email, 'otp' => $student->otp_code])
            ->assertOk()->assertJsonPath('full_name', 'New Person')->assertJsonPath('registration_id', "AIXX-REG-{$student->id}");
    }

    public function test_certificate_codes_expire_and_are_limited(): void
    {
        Notification::fake();
        $student = $this->student();
        $send = fn () => $this->postJson('/api/certificate/register-or-login', ['email' => $student->email]);
        $verify = fn (string $otp) => $this->postJson('/api/certificate/verify-code', ['email' => $student->email, 'otp' => $otp]);

        $send()->assertOk();
        $this->travel(11)->minutes();
        $verify($student->fresh()->otp_code)->assertStatus(422);

        $this->travel(16)->minutes();
        foreach (range(1, 5) as $i) {
            $send()->assertOk();
        }
        $send()->assertStatus(429);
        foreach (range(1, 5) as $i) {
            $verify('000000')->assertStatus(422);
        }
        $verify($student->fresh()->otp_code)->assertStatus(429);
    }

    public function test_migration_resets_old_certificate_links(): void
    {
        $students = collect([$this->student(), $this->student()]);

        (require database_path('migrations/2026_12_29_000001_reset_certificate_portal_tokens.php'))->up();

        foreach ($students as $student) {
            $this->getJson("/api/certificate/profile?token={$student->uuid}")->assertNotFound();
            $this->assertSame($student->only('email', 'registration_id', 'password'), $student->fresh()->only('email', 'registration_id', 'password'));
        }
        $this->assertCount(2, Student::pluck('uuid')->filter(fn ($uuid) => Str::isUuid($uuid))->unique());
    }

    public function test_certificate_profile_cannot_change_the_email(): void
    {
        $student = $this->student();
        $body = ['token' => $student->uuid, 'full_name' => 'New Name', 'phone' => '1', 'country' => 'SG', 'company_name' => 'A', 'academic_institution' => 'B', 'gender' => 'Other'];

        $this->putJson('/api/certificate/profile', $body + ['email' => 'attacker@example.com'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->putJson('/api/certificate/profile', $body + ['email' => $student->email])->assertOk()->assertJsonPath('full_name', 'New Name');
        $this->assertSame($student->email, $student->fresh()->email);
    }

    // ── Token expiry ─────────────────────────────────────────────

    public function test_web_learner_token_expires_but_mobile_token_does_not(): void
    {
        $student = $this->student();
        $web = $this->login($student, 'secret123', ['X-Client' => 'web'])->assertOk()->json('token');
        $mobile = $this->login($student, 'secret123', ['X-Client' => ''])->assertOk()->json('token');

        $this->assertNull(PersonalAccessToken::findToken($mobile)->expires_at);
        $this->assertSame('mobile', PersonalAccessToken::findToken($mobile)->name);

        $this->getJson('/api/me', $this->bearer($web))->assertOk();
        $this->travel(8)->days();
        $this->getJson('/api/me', $this->bearer($web))->assertUnauthorized();
        $this->getJson('/api/me', $this->bearer($mobile))->assertOk();
    }

    public function test_admin_token_expires_after_a_day(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret123')]);
        $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret123'])->assertOk()->json('token');

        $this->getJson('/api/profile', $this->bearer($token))->assertOk();
        $this->travel(25)->hours();
        $this->getJson('/api/profile', $this->bearer($token))->assertUnauthorized();
    }
}
