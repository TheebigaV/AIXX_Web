<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Creator: centrally managed AI providers (credentials encrypted, costs and
 * budgets), an audit record of every AI generation run, and the review trail of
 * each question through SME level 1, SME level 2, ECS and content release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();      // gemini | openai | anthropic ...
            $table->string('driver', 50);               // implementation key in config/ai.php
            $table->string('label');
            $table->string('model');
            $table->text('api_key')->nullable();        // encrypted; falls back to the env key
            $table->string('base_url')->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->boolean('is_default')->default(false);
            $table->decimal('input_cost_per_million', 10, 4)->default(0);  // USD per 1M input tokens
            $table->decimal('output_cost_per_million', 10, 4)->default(0); // USD per 1M output tokens
            $table->decimal('monthly_budget_usd', 10, 2)->nullable();      // null = no cap
            $table->json('settings')->nullable();                           // e.g. {"temperature": 0.4}
            $table->timestamps();
        });

        Schema::create('ai_generation_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30);                 // module_mcqs | question_regeneration
            $table->foreignId('training_id')->constrained('trainings')->cascadeOnDelete();
            $table->foreignId('training_module_id')->constrained('training_modules')->cascadeOnDelete();
            $table->foreignId('training_question_id')->nullable()->constrained('training_questions')->nullOnDelete();
            $table->foreignId('ai_provider_id')->nullable()->constrained('ai_providers')->nullOnDelete();
            $table->string('provider', 50);
            $table->string('model');
            $table->string('prompt_version', 20);
            $table->string('status', 20)->default('queued'); // queued | running | completed | failed
            $table->unsignedSmallInteger('requested_count')->default(0);
            $table->unsignedSmallInteger('created_count')->default(0);
            $table->unsignedSmallInteger('rejected_count')->default(0);
            $table->json('options')->nullable();        // difficulty mix, instructions, reviewer comment
            $table->json('rejected_items')->nullable(); // [{index, reasons}]
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->text('error')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable(); // admin user id
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['provider', 'created_at']);
        });

        Schema::table('training_questions', function (Blueprint $table) {
            $table->string('review_stage', 20)->nullable()->after('status'); // sme1 | sme2 | ecs | release
            $table->foreignId('ai_generation_run_id')->nullable()->after('source')->constrained('ai_generation_runs')->nullOnDelete();
        });

        Schema::create('question_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_question_id')->constrained('training_questions')->cascadeOnDelete();
            $table->string('stage', 20)->nullable();   // stage the question was at when this happened
            $table->string('action', 30);              // generated | approve | reject | edit | request_regeneration | regenerated | publish | archive
            $table->unsignedBigInteger('reviewer_id')->nullable(); // admin user id; null for system actions
            $table->text('comment')->nullable();
            $table->json('changes')->nullable();       // edit: {field: {from, to}}
            $table->timestamps();
            $table->index(['training_question_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_reviews');
        Schema::table('training_questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_generation_run_id');
            $table->dropColumn('review_stage');
        });
        Schema::dropIfExists('ai_generation_runs');
        Schema::dropIfExists('ai_providers');
    }
};
