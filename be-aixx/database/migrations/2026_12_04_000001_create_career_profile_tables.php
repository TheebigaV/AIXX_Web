<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 — individual career development: full learner profile (education,
 * experience, skills, outside certifications, career goals), the skills and
 * job-role catalogues, job postings, skill-gap analyses and career roadmaps.
 * All tables are new; existing tables only gain nullable columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('headline')->nullable();
            $table->text('summary')->nullable();
            $table->string('location')->nullable();
            $table->string('employment_status', 30)->nullable(); // student | graduate | employed | unemployed | self_employed
            $table->string('job_title')->nullable();
        });

        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('category')->nullable();
            $table->text('description')->nullable();
            $table->string('source', 20)->default('admin'); // admin | ai | user
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('job_roles', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('slug')->unique();
            $table->string('industry')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('job_role_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_role_id')->constrained('job_roles')->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->unsignedTinyInteger('required_level')->default(3); // 1 awareness .. 5 expert
            $table->string('importance', 20)->default('essential');   // essential | desirable
            $table->timestamps();
            $table->unique(['job_role_id', 'skill_id']);
        });

        // Which AIXX courses build which skills (used to recommend courses for gaps).
        Schema::create('training_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_id')->constrained('trainings')->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->unsignedTinyInteger('level')->default(2);
            $table->timestamps();
            $table->unique(['training_id', 'skill_id']);
        });

        Schema::create('student_educations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('institution_name');
            $table->string('qualification');
            $table->string('level', 30)->nullable(); // o_level | a_level | certificate | diploma | bachelor | master | doctorate | other
            $table->string('field_of_study')->nullable();
            $table->string('grade')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('is_current')->default(false);
            $table->timestamps();
        });

        Schema::create('student_experiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('company');
            $table->string('title');
            $table->string('employment_type', 30)->nullable(); // full_time | part_time | contract | internship | volunteer
            $table->string('location')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('is_current')->default(false);
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('student_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->unsignedTinyInteger('level')->default(2);
            $table->decimal('years', 4, 1)->nullable();
            $table->string('source', 20)->default('self'); // self | course | qualification
            $table->timestamps();
            $table->unique(['student_id', 'skill_id']);
        });

        Schema::create('student_career_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('job_role_id')->nullable()->constrained('job_roles')->nullOnDelete();
            $table->string('title');
            $table->date('target_date')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('job_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete(); // posting organisation
            $table->foreignId('job_role_id')->nullable()->constrained('job_roles')->nullOnDelete();
            $table->string('title');
            $table->string('company_name');
            $table->string('location')->nullable();
            $table->string('employment_type', 30)->nullable();
            $table->string('work_mode', 20)->nullable(); // onsite | remote | hybrid
            $table->text('description');
            $table->string('salary_range')->nullable();
            $table->string('source', 20)->default('organisation'); // organisation | admin | import
            $table->string('source_url')->nullable();
            $table->string('status', 20)->default('open'); // draft | open | closed
            $table->string('requirements_status', 20)->default('pending'); // pending | extracted | manual | failed
            $table->text('requirements_summary')->nullable();
            $table->date('closes_at')->nullable();
            $table->unsignedBigInteger('created_by_student_id')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('job_posting_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_posting_id')->constrained('job_postings')->cascadeOnDelete();
            $table->foreignId('skill_id')->constrained('skills')->cascadeOnDelete();
            $table->unsignedTinyInteger('required_level')->default(3);
            $table->string('importance', 20)->default('essential');
            $table->timestamps();
            $table->unique(['job_posting_id', 'skill_id']);
        });

        Schema::create('saved_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('job_posting_id')->constrained('job_postings')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['student_id', 'job_posting_id']);
        });

        Schema::create('skill_gap_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('job_role_id')->nullable()->constrained('job_roles')->nullOnDelete();
            $table->foreignId('job_posting_id')->nullable()->constrained('job_postings')->nullOnDelete();
            $table->string('target_title');
            $table->unsignedTinyInteger('match_score')->default(0); // 0-100
            $table->json('matched')->nullable(); // [{skill_id, name, required_level, current_level}]
            $table->json('gaps')->nullable();    // [{skill_id, name, required_level, current_level, importance}]
            $table->text('ai_summary')->nullable();
            $table->json('ai_recommendations')->nullable();
            $table->string('ai_status', 20)->default('skipped'); // skipped | completed | failed
            $table->string('ai_error')->nullable();
            $table->timestamps();
        });

        Schema::create('career_roadmaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('skill_gap_analysis_id')->nullable()->constrained('skill_gap_analyses')->nullOnDelete();
            $table->string('target_title');
            $table->string('status', 20)->default('active'); // active | archived | completed
            $table->text('summary')->nullable();
            $table->string('generated_by', 10)->default('rules'); // rules | ai
            $table->date('target_date')->nullable();
            $table->timestamps();
        });

        Schema::create('career_roadmap_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('career_roadmap_id')->constrained('career_roadmaps')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('type', 20); // skill | aixx_course | institution_course
            $table->foreignId('skill_id')->nullable()->constrained('skills')->nullOnDelete();
            $table->foreignId('training_id')->nullable()->constrained('trainings')->nullOnDelete();
            $table->unsignedBigInteger('institution_course_id')->nullable(); // FK added in phase 2 migration
            $table->string('title');
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending'); // pending | in_progress | completed | skipped
            $table->date('target_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        // Career AI calls are logged with the Module Creator runs so one budget and usage report covers both.
        Schema::table('ai_generation_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('training_id')->nullable()->change();
            $table->unsignedBigInteger('training_module_id')->nullable()->change();
            $table->unsignedBigInteger('student_id')->nullable();
            $table->unsignedBigInteger('tenant_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_generation_runs', function (Blueprint $table) {
            $table->dropColumn(['student_id', 'tenant_id']);
        });

        foreach ([
            'career_roadmap_items', 'career_roadmaps', 'skill_gap_analyses', 'saved_jobs', 'job_posting_skills',
            'job_postings', 'student_career_goals', 'student_skills', 'student_experiences', 'student_educations',
            'training_skills', 'job_role_skills', 'job_roles', 'skills',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['headline', 'summary', 'location', 'employment_status', 'job_title']);
        });
    }
};
