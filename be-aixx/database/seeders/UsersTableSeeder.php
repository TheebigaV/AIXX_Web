<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Local / test admin accounts. No password is stored in the code:
 * - SEED_ADMIN_PASSWORD in .env is used if set,
 * - otherwise a random password is generated and printed once in the seeder output.
 * Existing accounts are never changed, and nothing is created in production.
 */
class UsersTableSeeder extends Seeder
{
    public const ADMINS = [
        'admin@gmail.com' => 'Admin User',
        'admin@example.com' => 'Admin Example',
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('UsersTableSeeder skipped in production: create real admins with php artisan app:create-super-admin-role.');
            return;
        }

        $configured = env('SEED_ADMIN_PASSWORD');

        foreach (self::ADMINS as $email => $name) {
            if (User::where('email', $email)->exists()) {
                $this->command?->line("Admin {$email} already exists: password not changed.");
                continue;
            }

            $password = $configured ?: Str::password(16);

            User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            $this->command?->warn($configured
                ? "Created admin {$email} with SEED_ADMIN_PASSWORD from .env."
                : "Created admin {$email} with password: {$password}  (shown once, save it)");
        }
    }
}
