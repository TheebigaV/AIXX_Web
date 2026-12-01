<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - Separate certification question bank (training_questions.bank) and blueprints that
 *   draw from it and balance by module or by competency.
 * - Question versions: a change to a published question becomes a new reviewed version
 *   that supersedes it on release, so learner attempts keep the wording they saw.
 * - AI-drafted lesson content and knowledge checks, reviewed like questions before release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_questions', function (Blueprint $table) {
            $table->string('bank', 20)->default('module')->after('training_module_id')->index(); // module | certification
            $table->unsignedInteger('version')->default(1)->after('ai_generation_run_id');
            $table->foreignId('supersedes_id')->nullable()->after('version')->constrained('training_questions')->nullOnDelete();
        });

        Schema::table('assessment_blueprints', function (Blueprint $table) {
            $table->string('question_source', 30)->default('module_bank')->after('max_attempts'); // module_bank | certification_bank
            $table->string('group_by', 20)->default('module')->after('question_source');           // module | competency
        });

        Schema::create('content_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_module_id')->constrained('training_modules')->cascadeOnDelete();
            $table->string('lang', 10)->default('en');
            $table->string('kind', 30); // lesson | knowledge_checks
            $table->json('payload');
            $table->string('status', 20)->default('draft')->index();
            $table->string('review_stage', 20)->nullable();
            $table->string('source', 20)->default('ai');
            $table->foreignId('ai_generation_run_id')->nullable()->constrained('ai_generation_runs')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create('content_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_draft_id')->constrained('content_drafts')->cascadeOnDelete();
            $table->string('stage', 20)->nullable();
            $table->string('action', 30);
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->text('comment')->nullable();
            $table->json('changes')->nullable();
            $table->timestamps();
            $table->index(['content_draft_id', 'id']);
        });

        Schema::table('ai_generation_runs', function (Blueprint $table) {
            $table->foreignId('content_draft_id')->nullable()->after('training_question_id')->constrained('content_drafts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_generation_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('content_draft_id');
        });
        Schema::dropIfExists('content_reviews');
        Schema::dropIfExists('content_drafts');
        Schema::table('assessment_blueprints', function (Blueprint $table) {
            $table->dropColumn(['question_source', 'group_by']);
        });
        Schema::table('training_questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supersedes_id');
            $table->dropIndex(['bank']);
            $table->dropColumn(['bank', 'version']);
        });
    }
};
