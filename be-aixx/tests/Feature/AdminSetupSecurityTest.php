<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\UsersTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminSetupSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_setup_permissions_now_is_disabled_and_grants_nothing(): void
    {
        $demo = User::factory()->create(['email' => 'admin@example.com']);

        $this->getJson('/api/setup-permissions-now')->assertStatus(410);

        $this->assertFalse($demo->fresh()->hasRole('Super Admin'));
        $this->assertNull(Role::where('name', 'Super Admin')->first());
    }

    public function test_setup_permissions_needs_an_existing_super_admin_and_never_promotes_the_caller(): void
    {
        $this->getJson('/api/setup-permissions')->assertUnauthorized();

        $admin = User::factory()->create();
        Sanctum::actingAs($admin, ['*'], 'sanctum');
        $this->getJson('/api/setup-permissions')->assertForbidden();
        $this->assertFalse($admin->fresh()->hasRole('Super Admin'));

        $this->app['auth']->forgetGuards();
        $super = User::factory()->create();
        $super->assignRole(Role::create(['name' => 'Super Admin', 'guard_name' => 'web']));
        Sanctum::actingAs($super, ['*'], 'sanctum');
        $this->getJson('/api/setup-permissions')->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Role::findByName('Super Admin', 'web')->hasPermissionTo('admin-certificates'));
        $this->assertFalse($admin->fresh()->hasRole('Super Admin'));
    }

    public function test_setup_command_creates_permissions_and_promotes_only_the_given_admin(): void
    {
        $chosen = User::factory()->create(['email' => 'owner@aixx.test']);
        $other = User::factory()->create();

        $this->artisan('app:setup-permissions', ['--email' => 'owner@aixx.test'])->assertSuccessful();
        $this->artisan('app:setup-permissions', ['--email' => 'missing@aixx.test'])->assertFailed();

        $this->assertTrue($chosen->fresh()->hasRole('Super Admin'));
        $this->assertFalse($other->fresh()->hasRole('Super Admin'));
    }

    public function test_users_seeder_uses_env_or_random_password_and_never_overwrites(): void
    {
        $existing = User::factory()->create(['email' => 'admin@gmail.com', 'password' => Hash::make('keep-this-one')]);
        putenv('SEED_ADMIN_PASSWORD=from-env-123');
        $_ENV['SEED_ADMIN_PASSWORD'] = $_SERVER['SEED_ADMIN_PASSWORD'] = 'from-env-123';

        try {
            $this->seed(UsersTableSeeder::class);
        } finally {
            putenv('SEED_ADMIN_PASSWORD');
            unset($_ENV['SEED_ADMIN_PASSWORD'], $_SERVER['SEED_ADMIN_PASSWORD']);
        }

        $this->assertTrue(Hash::check('keep-this-one', $existing->fresh()->password));
        $created = User::where('email', 'admin@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('from-env-123', $created->password));

        // Without SEED_ADMIN_PASSWORD a random one is used.
        $created->delete();
        $this->seed(UsersTableSeeder::class);
        $this->assertFalse(Hash::check('from-env-123', User::where('email', 'admin@example.com')->firstOrFail()->password));
    }

    public function test_seeders_create_no_admins_and_promote_no_one_in_production(): void
    {
        $demo = User::factory()->create(['email' => 'admin@example.com']);
        $this->app['env'] = 'production';

        // Called directly: db:seed itself asks for confirmation in production.
        (new UsersTableSeeder())->run();
        (new RoleAndPermissionSeeder())->run();

        $this->assertFalse(User::where('email', 'admin@gmail.com')->exists());
        $this->assertFalse($demo->fresh()->hasRole('Super Admin'));
    }
}
