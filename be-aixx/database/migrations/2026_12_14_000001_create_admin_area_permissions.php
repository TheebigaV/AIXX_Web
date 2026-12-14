<?php

use App\Support\AdminPermissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the admin-area permissions checked by the `admin.can` middleware, plus the
 * projects-* permissions ProjectPolicy checks (they were never created before), and gives
 * them to every existing "Super Admin" role, so current super admins keep access.
 * Safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $names = array_merge(AdminPermissions::ALL, AdminPermissions::PROJECTS);

        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        Role::where('name', 'Super Admin')->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($names));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::whereIn('name', array_merge(AdminPermissions::ALL, AdminPermissions::PROJECTS))->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
