<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\PermissionSetupService;
use Illuminate\Console\Command;

/**
 * Server-only replacement for the old unauthenticated GET /api/setup-permissions-now.
 */
class SetupPermissions extends Command
{
    protected $signature = 'app:setup-permissions
        {--email= : Also give the Super Admin role to this existing admin account}';

    protected $description = 'Create all admin permissions, give them to the Super Admin role, and optionally make one admin Super Admin';

    public function handle(PermissionSetupService $setup): int
    {
        $result = $setup->run();
        $this->info("✓ {$result['permissions_count']} permissions created and given to the Super Admin role.");

        if ($email = $this->option('email')) {
            $user = User::where('email', $email)->first();
            if (!$user) {
                $this->error("✗ No admin user with email {$email}.");
                return self::FAILURE;
            }
            $user->assignRole($result['role']);
            $this->info("✓ {$email} is now Super Admin.");
        }

        return self::SUCCESS;
    }
}
