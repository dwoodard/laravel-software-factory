<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a pipeline run hands a person: one commit's patch from its own working copy, with the criteria results and the
     * reviewer's findings at the time, waiting for the person to accept or reject it. Nothing leaves the factory without that.
     */
    public function up(): void
    {
        Schema::create('factory_change_sets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('work_item_id')->constrained('factory_work_items')->cascadeOnDelete();
            $table->foreignId('workflow_run_id')->constrained('factory_workflow_runs')->cascadeOnDelete();
            $table->string('base_commit', 40);
            $table->string('branch');
            $table->string('commit', 40)->nullable();
            $table->string('patch_path')->nullable();
            $table->unsignedInteger('files_changed')->default(0);
            $table->unsignedInteger('insertions')->default(0);
            $table->unsignedInteger('deletions')->default(0);
            $table->boolean('too_large')->default(false);
            $table->json('files')->nullable();
            $table->json('criteria_summary')->nullable();
            $table->text('review_findings')->nullable();
            $table->string('status')->default('pending_review');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->string('applied_ref')->nullable();
            $table->timestamps();
            $table->unique('workflow_run_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_change_sets');
    }
};
