<?php

namespace App\Console\Commands;

use App\Models\RoleAndPermission\Role;
use Illuminate\Console\Command;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

class CreateSuperAdminRole extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:create-super-admin-role
        {--email=cs@aixx.com.sg : Super admin account to create or update}
        {--password= : Password for a NEW account (default: random, printed once)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create the Super Admin role with every permission and give it to an admin account';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $role = Role::firstOrCreate([
                'name' => config('role.superAdmin'),
            ]
        );

        $role->revokePermissionTo(Permission::all());

        $permissions = Permission::all();

        $this->givePermissions($role, $permissions);

        // No password in the code: an existing account keeps its password; a new account gets
        // --password, or a random one that is printed once.
        $email = (string) $this->option('email');
        $user = User::where('email', $email)->first();
        if (!$user) {
            $password = $this->option('password') ?: Str::password(20);
            $user = User::create([
                'name' => 'Super Admin',
                'email' => $email,
                'email_verified_at' => Carbon::now()->toDateTimeString(),
                'password' => Hash::make($password),
            ]);
            if (!$this->option('password')) {
                $this->warn("Created {$email} with password: {$password}  (shown once, save it)");
            }
        }

        $user->removeRole($role);
        $user->assignRole($role);
        $this->info('Super user role created successfully!');

    }

    private function givePermissions($role, $permissions)
    {
        foreach ($permissions as $permission)
        {
            $role->givePermissionTo($permission);
        }
    }
}
