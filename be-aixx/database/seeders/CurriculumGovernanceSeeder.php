<?php

namespace Database\Seeders;

use App\Services\ModuleCreator\Governance;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Module Creator permissions and roles: Curriculum Developer, SME Reviewer,
 * EduTech Curriculum Specialist, Content Release Admin, AI Administrator.
 * Super Admin (if present) also receives every permission. Safe to re-run.
 */
class CurriculumGovernanceSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Governance::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        foreach (Governance::ROLES as $role => $permissions) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web'])->givePermissionTo($permissions);
        }

        Role::where('name', 'Super Admin')->first()?->givePermissionTo(Governance::PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
