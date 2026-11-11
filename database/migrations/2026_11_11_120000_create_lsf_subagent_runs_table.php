<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A one-off agent run spawned for a single task. Not a WorkflowRun: it has no WorkItem and no steps.
        Schema::create('lsf_subagent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('lsf_factories')->cascadeOnDelete();
            $table->foreignId('parent_agent_id')->nullable()->constrained('lsf_agents')->nullOnDelete();
            $table->string('spawned_by')->default('system');
            // Where to report back to when the run settles. Both null for a run nobody is waiting on.
            $table->string('conversation_id', 36)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('prompt');
            $table->text('instructions')->nullable();
            $table->string('model')->nullable();
            $table->json('tools');
            $table->unsignedSmallInteger('max_tool_calls');
            $table->unsignedSmallInteger('timeout_seconds');
            $table->string('status')->default('pending');
            $table->string('limit')->nullable();
            $table->boolean('partial')->default(false);
            $table->longText('output')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['factory_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lsf_subagent_runs');
    }
};
