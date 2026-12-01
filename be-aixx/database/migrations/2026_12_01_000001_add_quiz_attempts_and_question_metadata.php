<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Question quality metadata (per-option explanations, difficulty, references,
 * publication status), module quiz attempts that serve a subset of the bank,
 * and the certification attempt limit with admin-granted extra attempts.
 * Existing questions become 'published', so nothing learners see changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_questions', function (Blueprint $table) {
            $table->json('option_explanations')->nullable()->after('explanation'); // {"A": "...", ...} by original letter
            $table->string('difficulty', 20)->nullable()->after('competency_tag');  // easy | medium | hard
            $table->json('question_references')->nullable()->after('difficulty');   // [{title, section, url}]; 'references' is reserved in MySQL
            $table->string('status', 20)->default('published')->after('question_references')->index();
            $table->string('source', 20)->default('manual')->after('status');       // manual | import | ai
        });

        // Module quiz settings per course: questions per attempt (null = whole bank) and pass mark.
        Schema::table('trainings', function (Blueprint $table) {
            $table->unsignedSmallInteger('module_quiz_question_count')->nullable();
            $table->unsignedTinyInteger('module_quiz_pass_mark')->default(70);
        });

        // Certification attempts allowed before an admin must grant more (null = unlimited).
        Schema::table('assessment_blueprints', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_attempts')->nullable()->after('pass_mark');
        });

        Schema::create('certification_attempt_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('training_id')->constrained('trainings')->cascadeOnDelete();
            $table->unsignedTinyInteger('extra_attempts');
            $table->text('reason');
            $table->unsignedBigInteger('granted_by')->nullable(); // admin user id
            $table->timestamps();
            $table->index(['student_id', 'training_id']);
        });

        Schema::create('module_quiz_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('training_module_id')->constrained('training_modules')->cascadeOnDelete();
            $table->string('status', 20)->default('in_progress');
            $table->unsignedSmallInteger('total_questions');
            $table->unsignedSmallInteger('correct_count')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->boolean('passed')->nullable();
            $table->unsignedTinyInteger('pass_mark');
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['student_id', 'training_module_id', 'status']);
        });

        Schema::create('module_quiz_attempt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('module_quiz_attempt_id')->constrained('module_quiz_attempts')->cascadeOnDelete();
            $table->foreignId('training_question_id')->constrained('training_questions')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order');
            $table->json('options_mapping'); // displayed letter => original letter
            $table->string('selected_option', 2)->nullable();
            $table->boolean('is_correct')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_quiz_attempt_items');
        Schema::dropIfExists('module_quiz_attempts');
        Schema::dropIfExists('certification_attempt_grants');

        Schema::table('assessment_blueprints', function (Blueprint $table) {
            $table->dropColumn('max_attempts');
        });
        Schema::table('trainings', function (Blueprint $table) {
            $table->dropColumn(['module_quiz_question_count', 'module_quiz_pass_mark']);
        });
        Schema::table('training_questions', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['option_explanations', 'difficulty', 'question_references', 'status', 'source']);
        });
    }
};
