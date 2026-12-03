<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 — organisational workforce development: HR self-service on existing tenants,
 * employee invitations, business objectives with required competencies, and training
 * plans that become per-employee learning assignments. Existing tables only gain nullable columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('industry')->nullable();
            $table->string('size_band', 20)->nullable(); // 1-10 | 11-50 | 51-200 | 201-1000 | 1000+
            $table->text('description')->nullable();
            $table->unsignedBigInteger('registered_by_student_id')->nullable();
        });

        Schema::table('students', function (Blueprint $table) {
            $table->string('tenant_role', 20)->nullable(); // employee | hr_manager
            $table->foreignId('tenant_department_id')->nullable()->constrained('tenant_departments')->nullOnDelete();
        });

        Schema::create('tenant_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('tenant_department_id')->nullable()->constrained('tenant_departments')->nullOnDelete();
            $table->string('email');
            $table->string('full_name')->nullable();
            $table->string('job_title')->nullable();
            $table->string('role', 20)->default('employee'); // employee | hr_manager
            $table->string('token', 64)->unique();
            $table->string('status', 20)->default('pending'); // pending | accepted | declined | revoked
            $table->unsignedBigInteger('invited_by_student_id')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->index(['email', 'status']);
        });

        Schema::create('organisation_objectives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->date('target_date')->nullable();
            $table->string('status', 20)->default('draft'); // draft | analysed | planned | completed
            $table->text('ai_summary')->nullable();
            $table->unsignedBigInteger('created_by_student_id')->nullable();
            $table->timestamps();
        });

        Schema::create('objective_competencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_objective_id')->constrained('organisation_objectives')->cascadeOnDelete();
            $table->foreignId('tenant_department_id')->nullable()->constrained('tenant_departments')->nullOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->unsignedTinyInteger('required_level')->default(3);
            $table->unsignedSmallInteger('headcount_needed')->default(1);
            $table->string('importance', 20)->default('essential');
            $table->string('source', 10)->default('manual'); // manual | ai
            $table->text('rationale')->nullable();
            $table->timestamps();
        });

        Schema::create('training_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_objective_id')->constrained('organisation_objectives')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('status', 20)->default('draft'); // draft | approved | superseded
            $table->text('summary')->nullable();
            $table->string('generated_by', 10)->default('rules'); // rules | ai
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by_student_id')->nullable();
            $table->timestamps();
        });

        Schema::create('training_plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_plan_id')->constrained('training_plans')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete(); // employee
            $table->foreignId('skill_id')->nullable()->constrained('skills')->nullOnDelete();
            $table->foreignId('training_id')->nullable()->constrained('trainings')->nullOnDelete();
            $table->foreignId('institution_course_id')->nullable()->constrained('institution_courses')->nullOnDelete();
            $table->string('title');
            $table->string('priority', 10)->default('medium'); // high | medium | low
            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('planned'); // planned | removed | assigned
            $table->foreignId('learning_assignment_id')->nullable()->constrained('learning_assignments')->nullOnDelete();
            $table->timestamps();
        });

        // Per-employee assignments created from approved training plans.
        Schema::table('learning_assignments', function (Blueprint $table) {
            $table->foreignId('student_id')->nullable()->constrained('students')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('learning_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('student_id');
        });

        foreach (['training_plan_items', 'training_plans', 'objective_competencies', 'organisation_objectives', 'tenant_invitations'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('students', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_department_id');
            $table->dropColumn('tenant_role');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['industry', 'size_band', 'description', 'registered_by_student_id']);
        });
    }
};
