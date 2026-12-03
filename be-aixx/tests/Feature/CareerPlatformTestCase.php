<?php

namespace Tests\Feature;

use App\Models\JobRole;
use App\Models\Skill;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Shared helpers for the career platform (phases 1-3) feature tests. */
abstract class CareerPlatformTestCase extends TestCase
{
    use RefreshDatabase;

    /** Next faked Gemini JSON payload (null = provider error). */
    protected ?array $aiPayload = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => fn () => $this->aiPayload === null
            ? Http::response(['error' => ['message' => 'boom']], 400)
            : Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode($this->aiPayload)]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200],
            ])]);
    }

    protected function enableAi(array $payload): void
    {
        config(['ai.providers.gemini.api_key' => 'test-gemini-key']);
        $this->aiPayload = $payload;
    }

    protected function makeStudent(array $attrs = []): Student
    {
        return Student::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'registration_id' => 'AIXX-' . random_int(100000, 999999),
            'full_name' => 'Jane Doe',
            'email' => Str::lower(Str::random(8)) . '@example.com',
            'password' => bcrypt('secret123'),
        ], $attrs));
    }

    protected function bearer($tokenable): array
    {
        // The test app keeps the first authenticated user per guard; forget it so each token is resolved afresh.
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer ' . $tokenable->createToken('test')->plainTextToken, 'Accept' => 'application/json'];
    }

    /** "Data Analyst": SQL (essential, 4), Excel (essential, 3), Python (desirable, 3). */
    protected function dataAnalystRole(): JobRole
    {
        $role = JobRole::create(['title' => 'Data Analyst', 'slug' => 'data-analyst', 'industry' => 'IT']);
        foreach ([['SQL', 4, 'essential'], ['Excel', 3, 'essential'], ['Python', 3, 'desirable']] as [$name, $level, $imp]) {
            $skill = Skill::create(['name' => $name, 'slug' => Str::slug($name), 'category' => 'Data']);
            $role->skills()->attach($skill->id, ['required_level' => $level, 'importance' => $imp]);
        }

        return $role;
    }
}
