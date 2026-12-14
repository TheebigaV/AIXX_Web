<?php

namespace App\Services\Admin;

use App\Support\AdminPermissions;
use Database\Seeders\CurriculumGovernanceSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates every admin permission and gives all of them to the Super Admin role.
 * Used by `php artisan app:setup-permissions` and by GET /api/setup-permissions (Super Admin only).
 * It never gives a role to anyone.
 */
class PermissionSetupService
{
    public function run(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $entities = ['users', 'roles', 'categories', 'banners', 'settings', 'training', 'products', 'inquiries'];
        $actions = ['view', 'viewany', 'create', 'update', 'delete'];

        $permissions = ['dashboard-view'];
        foreach ($entities as $entity) {
            foreach ($actions as $action) {
                $permissions[] = $entity . '-' . $action;
            }
        }

        // Admin areas guarded by the admin.can middleware, and the projects-* policy permissions.
        $permissions = array_merge($permissions, AdminPermissions::ALL, AdminPermissions::PROJECTS);

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(['name' => $permission]);
        }

        // Module Creator permissions and governance roles (SME, ECS, content release, AI admin).
        (new CurriculumGovernanceSeeder())->run();

        $role = Role::updateOrCreate(['name' => 'Super Admin']);
        $role->givePermissionTo(Permission::where('guard_name', $role->guard_name)->get());

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return ['role' => $role, 'permissions_count' => count($permissions)];
    }
}
