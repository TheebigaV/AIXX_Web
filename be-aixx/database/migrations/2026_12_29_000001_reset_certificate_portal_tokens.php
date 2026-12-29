<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Certificate portal links given out before an emailed code was required never expire.
 * Replacing every student's uuid (the portal token) makes them all stop working; each
 * person gets a new one from POST /api/certificate/verify-code. No other table uses it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('students')->select('id')->chunkById(500, function ($students) {
            DB::transaction(function () use ($students) {
                foreach ($students as $student) {
                    DB::table('students')->where('id', $student->id)->update(['uuid' => (string) Str::uuid()]);
                }
            });
        });
    }

    public function down(): void
    {
        // The old tokens are not kept, so they cannot be restored.
    }
};
