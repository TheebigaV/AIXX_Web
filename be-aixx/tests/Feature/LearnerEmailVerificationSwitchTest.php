<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Notifications\MobileOtpNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LEARNER_EMAIL_VERIFICATION (config auth.learner_email_verification) switches the sign-up
 * email code on and off for /api/auth/register, /api/auth/login and /api/auth/resend-otp.
 */
class LearnerEmailVerificationSwitchTest extends TestCase
{
    use RefreshDatabase;

    private array $payload = ['full_name' => 'Kamal Perera', 'email' => 'kamal@example.com', 'password' => 'Secret123!'];

    private function unverifiedStudent(): Student
    {
        return Student::create([
            'uuid' => (string) Str::uuid(),
            'registration_id' => 'AIXX-ALM-' . random_int(1000, 9999),
            'full_name' => 'Old Signup',
            'email' => 'old@example.com',
            'password' => bcrypt('secret123'),
        ]);
    }

    public function test_switched_off_register_sends_no_code_and_signs_the_learner_in(): void
    {
        Notification::fake();
        config(['auth.learner_email_verification' => false]);

        $response = $this->postJson('/api/auth/register', $this->payload)
            ->assertCreated()
            ->assertJsonPath('requires_verification', false)
            ->assertJsonPath('student.email', 'kamal@example.com')
            ->assertJsonStructure(['message', 'email', 'registration_id', 'token', 'student']);

        Notification::assertNothingSent();
        $student = Student::where('email', 'kamal@example.com')->first();
        $this->assertNull($student->otp_code);
        $this->assertNull($student->email_verified_at, 'the email is not marked verified, so turning the switch on later still asks for it');

        $this->getJson('/api/me', ['Authorization' => 'Bearer ' . $response->json('token')])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'kamal@example.com', 'password' => 'Secret123!'])
            ->assertOk()->assertJsonStructure(['token', 'student']);
    }

    public function test_switched_off_login_accepts_unverified_accounts_and_resend_sends_nothing(): void
    {
        Notification::fake();
        config(['auth.learner_email_verification' => false]);
        $this->unverifiedStudent();

        $this->postJson('/api/auth/login', ['email' => 'old@example.com', 'password' => 'secret123'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'old@example.com', 'password' => 'wrong-pass'])->assertStatus(422);
        $this->postJson('/api/auth/resend-otp', ['email' => 'old@example.com'])->assertStatus(409);
        Notification::assertNothingSent();
    }

    public function test_switched_on_keeps_the_email_code_flow(): void
    {
        Notification::fake();
        config(['auth.learner_email_verification' => true]);

        $this->postJson('/api/auth/register', $this->payload)
            ->assertCreated()
            ->assertJsonPath('requires_verification', true)
            ->assertJsonMissingPath('token');

        $student = Student::where('email', 'kamal@example.com')->first();
        Notification::assertSentTo($student, MobileOtpNotification::class);

        $this->postJson('/api/auth/login', ['email' => 'kamal@example.com', 'password' => 'Secret123!'])
            ->assertStatus(403)->assertJsonPath('requires_verification', true);

        $this->postJson('/api/auth/verify-otp', ['email' => 'kamal@example.com', 'otp' => $student->otp_code])
            ->assertOk()->assertJsonStructure(['token', 'student']);
        $this->postJson('/api/auth/login', ['email' => 'kamal@example.com', 'password' => 'Secret123!'])->assertOk();
    }
}
