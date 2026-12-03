<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 — training institutions: institution accounts, their courses (with the skills
 * they build), learner applications, outside/verified qualifications and shareable
 * Career Passport links. All tables are new.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institutions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('type', 30)->default('training_centre'); // university | training_centre | professional_body | vocational | other
            $table->string('registration_number')->nullable();
            $table->string('email');
            $table->string('phone')->nullable();
            $table->string('website')->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->text('description')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | suspended | rejected
            $table->text('status_note')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        // Staff accounts of an institution (signed in with Sanctum on the 'institution' guard).
        Schema::create('institution_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 20)->default('owner'); // owner | staff
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('institution_courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->string('title');
            $table->string('qualification_name')->nullable(); // e.g. "BSc (Hons) in Computing"
            $table->string('awarding_body')->nullable();
            $table->string('level', 30)->nullable(); // short_course | certificate | diploma | higher_diploma | bachelor | master | professional
            $table->text('description')->nullable();
            $table->decimal('fees', 12, 2)->nullable();
            $table->string('currency', 3)->default('LKR');
            $table->string('duration_text')->nullable();
            $table->unsignedSmallInteger('duration_months')->nullable();
            $table->string('delivery_mode', 20)->nullable(); // onsite | online | hybrid
            $table->text('entry_requirements')->nullable();
            $table->string('city')->nullable();
            $table->json('intake_dates')->nullable();
            $table->string('application_url')->nullable();
            $table->string('status', 20)->default('draft'); // draft | published | archived
            $table->timestamps();
            $table->index(['status', 'institution_id']);
        });

        Schema::create('institution_course_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_course_id')->constrained('institution_courses')->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->unsignedTinyInteger('level')->default(3); // level a graduate reaches
            $table->timestamps();
            $table->unique(['institution_course_id', 'skill_id']);
        });

        Schema::create('course_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('institution_course_id')->constrained('institution_courses')->cascadeOnDelete();
            $table->string('status', 20)->default('submitted'); // submitted | under_review | accepted | rejected | enrolled | completed | withdrawn
            $table->text('message')->nullable();
            $table->string('preferred_intake')->nullable();
            $table->text('institution_note')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['student_id', 'status']);
        });

        Schema::create('student_certifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('institution_course_id')->nullable()->constrained('institution_courses')->nullOnDelete();
            $table->foreignId('course_application_id')->nullable()->constrained('course_applications')->nullOnDelete();
            $table->string('name');
            $table->string('issuer')->nullable();
            $table->date('issued_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->string('credential_id')->nullable();
            $table->string('credential_url')->nullable();
            $table->string('file_path')->nullable();
            $table->string('verification_status', 20)->default('self_declared'); // self_declared | verified | rejected
            $table->string('verified_by', 30)->nullable(); // institution | admin
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('career_passport_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->timestamps();
        });

        Schema::table('career_roadmap_items', function (Blueprint $table) {
            $table->foreign('institution_course_id')->references('id')->on('institution_courses')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('career_roadmap_items', function (Blueprint $table) {
            $table->dropForeign(['institution_course_id']);
        });

        foreach (['career_passport_shares', 'student_certifications', 'course_applications', 'institution_course_skills', 'institution_courses', 'institution_users', 'institutions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
