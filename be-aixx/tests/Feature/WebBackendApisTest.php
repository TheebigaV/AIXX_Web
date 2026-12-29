<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Category;
use App\Models\CertificateAttempt;
use App\Models\Document;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\Project;
use App\Models\Student;
use App\Models\Training;
use App\Models\User;
use App\Support\AdminPermissions;
use App\Types;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Backend endpoints added for the web (routes/api.php, routes/learner-web.php). */
class WebBackendApisTest extends TestCase
{
    use RefreshDatabase;

    private function student(array $attrs = []): Student
    {
        return Student::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'registration_id' => 'AIXX-STU-' . random_int(1000, 99999),
            'full_name' => 'Jane Doe',
            'email' => Str::random(8) . '@example.com',
            'password' => bcrypt('secret123'),
        ], $attrs));
    }

    private function admin(array $permissions = []): User
    {
        $this->app['auth']->forgetGuards();
        $user = User::factory()->create();
        // Pass the 'web' permission models: after Sanctum::actingAs the default guard is 'sanctum'.
        $permissions && $user->givePermissionTo(\Spatie\Permission\Models\Permission::whereIn('name', $permissions)->where('guard_name', 'web')->get());
        Sanctum::actingAs($user, ['*'], 'sanctum');
        return $user;
    }

    // --- Web learner login ---------------------------------------------------

    public function test_student_login_gives_verified_students_a_bearer_token_for_learner_apis(): void
    {
        $student = $this->student(['email_verified_at' => now()]);

        $res = $this->postJson('/api/student/login', ['email' => $student->email, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('token', $student->uuid)          // old field unchanged
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('requires_verification', false);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', ['Authorization' => 'Bearer ' . $res->json('access_token')])
            ->assertOk()->assertJsonPath('profile.email', $student->email);
    }

    public function test_student_login_gives_no_bearer_token_to_unverified_students(): void
    {
        $student = $this->student();

        $this->postJson('/api/student/login', ['email' => $student->email, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('token', $student->uuid)
            ->assertJsonPath('access_token', null)
            ->assertJsonPath('requires_verification', true);
        $this->assertSame(0, $student->tokens()->count());
    }

    // --- Public routes the web already calls --------------------------------

    public function test_products_all_and_random_return_only_active_products(): void
    {
        Product::create(['name' => 'On', 'slug' => 'on', 'is_active' => true]);
        Product::create(['name' => 'On 2', 'slug' => 'on-2', 'is_active' => true]);
        Product::create(['name' => 'Off', 'slug' => 'off', 'is_active' => false]);

        $this->getJson('/api/products/all')->assertOk()->assertJsonCount(2, 'data')->assertJsonMissing(['slug' => 'off']);
        $this->getJson('/api/products/random/1')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/products/random/10')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_public_projects_routes(): void
    {
        $on = Project::create(['title' => 'Smart Port', 'slug' => 'smart-port', 'description' => 'x', 'date' => '2026-01-01', 'is_active' => true]);
        $off = Project::create(['title' => 'Hidden', 'slug' => 'hidden', 'description' => 'x', 'date' => '2026-01-01', 'is_active' => false]);

        $this->getJson('/api/projects')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/projects/all')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/projects/random/3')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/projects/smart-port/by-slug')->assertOk()->assertJsonPath('data.slug', 'smart-port');
        $this->getJson("/api/projects/{$on->id}")->assertOk()->assertJsonPath('data.id', $on->id);
        $this->getJson("/api/projects/{$off->id}")->assertNotFound();
    }

    public function test_public_banner_and_category_by_id_hide_inactive_items(): void
    {
        $banner = Banner::create(['page' => 'home', 'title_1' => 'Hello', 'is_active' => true]);
        $hiddenBanner = Banner::create(['page' => 'home', 'title_1' => 'Hidden', 'is_active' => false]);
        $category = Category::create(['name' => 'AI', 'slug' => 'ai', 'is_active' => true]);
        $hiddenCategory = Category::create(['name' => 'Old', 'slug' => 'old', 'is_active' => false]);

        $this->getJson("/api/banners/{$banner->id}")->assertOk()->assertJsonPath('data.id', $banner->id);
        $this->getJson("/api/banners/{$hiddenBanner->id}")->assertNotFound();
        $this->getJson("/api/categories/{$category->id}")->assertOk()->assertJsonPath('data.id', $category->id);
        $this->getJson("/api/categories/{$hiddenCategory->id}")->assertNotFound();
        $this->getJson('/api/categories/ai/by-slug')->assertOk();   // existing route still works
    }

    public function test_certificate_course_details(): void
    {
        $student = $this->student(['enrolled_courses' => [['course_id' => 'sql-101', 'title' => 'SQL 101', 'status' => 'Enrolled']]]);

        $this->getJson('/api/certificate/course-details')->assertUnauthorized();
        $headers = ['Authorization' => 'Bearer ' . $student->createToken('web')->plainTextToken];
        $this->getJson('/api/certificate/course-details', $headers)
            ->assertOk()->assertJsonPath('course_id', 'free-ai-certificate');
        $this->getJson('/api/certificate/course-details?course_id=sql-101', $headers)
            ->assertOk()->assertJsonPath('title', 'SQL 101');
        $this->getJson('/api/certificate/course-details?course_id=nope', $headers)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/certificate/course-details?registration_id=' . $student->registration_id)->assertUnauthorized();
    }

    // --- Admin --------------------------------------------------------------

    public function test_admin_products_all_and_image_delete_only_for_own_images(): void
    {
        $admin = $this->admin();
        $product = Product::create(['name' => 'P', 'slug' => 'p', 'is_active' => true]);
        $other = Product::create(['name' => 'Q', 'slug' => 'q', 'is_active' => true]);
        $mine = Document::create(['user_id' => $admin->id, 'file_name' => 'products/a.png', 'type' => Types::SubProductImage, 'documentable_type' => Product::class, 'documentable_id' => $product->id]);
        $theirs = Document::create(['user_id' => $admin->id, 'file_name' => 'products/b.png', 'type' => Types::SubProductImage, 'documentable_type' => Product::class, 'documentable_id' => $other->id]);

        $this->getJson('/api/admin/products/all')->assertOk()->assertJsonCount(2, 'data');
        $this->deleteJson("/api/admin/products/{$product->id}/images/{$theirs->id}")->assertNotFound();
        $this->deleteJson("/api/admin/products/{$product->id}/images/{$mine->id}")->assertOk();
        $this->assertSoftDeleted($mine);
        $this->assertNotSoftDeleted($theirs);
    }

    public function test_admin_projects_routes(): void
    {
        // Plain admins are refused (ProjectPolicy), admins with the projects-* permissions get in.
        $this->admin();
        $this->getJson('/api/admin/projects')->assertForbidden();
        $admin = $this->admin(AdminPermissions::PROJECTS);
        $project = Project::create(['title' => 'Smart Port', 'slug' => 'smart-port', 'description' => 'x', 'date' => '2026-01-01', 'is_active' => false]);
        $other = Project::create(['title' => 'Other', 'slug' => 'other', 'description' => 'x', 'date' => '2026-01-01', 'is_active' => true]);
        $theirs = Document::create(['user_id' => $admin->id, 'file_name' => 'projects/b.png', 'type' => 'project_image', 'documentable_type' => Project::class, 'documentable_id' => $other->id]);
        $mine = Document::create(['user_id' => $admin->id, 'file_name' => 'projects/a.png', 'type' => 'project_image', 'documentable_type' => Project::class, 'documentable_id' => $project->id]);

        $this->getJson('/api/admin/projects')->assertOk()->assertJsonCount(2, 'data');   // admins also see inactive
        $this->getJson('/api/admin/projects/all')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/admin/projects/{$project->id}")->assertOk();
        $this->deleteJson("/api/admin/projects/{$project->id}/images/{$theirs->id}")->assertNotFound();
        $this->deleteJson("/api/admin/projects/{$project->id}/images/{$mine->id}")->assertOk();
        $this->deleteJson("/api/admin/projects/{$project->id}")->assertOk();
    }

    public function test_admin_certificates_list_with_filters(): void
    {
        $training = Training::create(['name' => 'SQL', 'slug' => 'sql', 'type' => 'courses', 'is_active' => true]);
        $jane = $this->student(['full_name' => 'Jane Doe']);
        $john = $this->student(['full_name' => 'John Roe']);
        CertificateAttempt::create(['student_id' => $jane->id, 'training_id' => $training->id, 'score' => 90, 'passed' => true, 'is_completed' => true]);
        CertificateAttempt::create(['student_id' => $john->id, 'training_id' => $training->id, 'score' => 80, 'passed' => true, 'is_completed' => true, 'revoked_at' => now()]);
        CertificateAttempt::create(['student_id' => $john->id, 'training_id' => $training->id, 'score' => 20, 'passed' => false, 'is_completed' => true]);

        $this->admin([AdminPermissions::CERTIFICATES]);
        $this->getJson('/api/admin/certificates')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonStructure(['data' => [['id', 'student' => ['full_name', 'email'], 'training' => ['name'], 'certificate_token', 'verify_url', 'issued_at', 'status']]]);
        $this->getJson('/api/admin/certificates?status=active')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.student.full_name', 'Jane Doe');
        $this->getJson('/api/admin/certificates?status=revoked')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'revoked');
        $this->getJson('/api/admin/certificates?search=John')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_sensitive_admin_areas_need_permission_and_super_admin_has_it(): void
    {
        $checks = [
            ['GET', '/api/admin/students'], ['GET', '/api/admin/tenants'], ['GET', '/api/admin/ambassadors'],
            ['GET', '/api/admin/course-cms/questions'], ['GET', '/api/admin/contributors'], ['GET', '/api/admin/certificates'],
            ['POST', '/api/admin/certificate/issue'], ['GET', '/api/admin/learning-assignments'], ['GET', '/api/admin/institutions'],
            ['GET', '/api/admin/payments'], ['GET', '/api/admin/analytics/funnel'],
        ];

        $this->admin();
        foreach ($checks as [$method, $uri]) {
            $this->json($method, $uri)->assertForbidden();
        }

        // The migration gives every admin-area permission to Super Admin.
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $role->givePermissionTo(AdminPermissions::ALL);
        $super = $this->admin();
        $super->assignRole($role);
        foreach ($checks as [$method, $uri]) {
            $this->assertNotSame(403, $this->json($method, $uri)->status(), "$method $uri");
        }

        // Areas the current admin screens use stay open to every admin.
        $this->admin();
        $this->getJson('/api/admin/trainings')->assertOk();
        $this->getJson('/api/admin/products')->assertOk();
    }

    // --- Learner web extras ---------------------------------------------------

    public function test_me_payments_lists_only_the_learners_own_payments(): void
    {
        $student = $this->student(['email_verified_at' => now()]);
        $other = $this->student();
        PaymentTransaction::create(['provider' => 'maribank', 'external_id' => 'evt_1', 'student_id' => $student->id, 'amount' => 49.90, 'currency' => 'SGD', 'status' => 'succeeded', 'payload' => ['secret' => 'x']]);
        PaymentTransaction::create(['provider' => 'maribank', 'external_id' => 'evt_2', 'student_id' => $other->id, 'amount' => 10, 'currency' => 'SGD', 'status' => 'succeeded']);

        $this->getJson('/api/me/payments')->assertUnauthorized();

        $this->getJson('/api/me/payments', ['Authorization' => 'Bearer ' . $student->createToken('web')->plainTextToken, 'Origin' => 'http://localhost:3000'])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reference', 'evt_1')
            ->assertJsonPath('data.0.amount', 49.9)
            ->assertJsonMissingPath('data.0.payload');
    }
}
