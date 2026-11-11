<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('factory_projects', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->nullable()->unique();
            $table->string('name');
            $table->string('repository_url')->nullable();
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('factory_project_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('factory_projects')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
        });

        Schema::create('factory_instances', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained('factory_projects')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('mission')->nullable();
            $table->string('lifecycle')->default('persistent');
            $table->string('status')->default('active');
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'slug']);
        });

        Schema::create('factory_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->string('name');
            $table->string('runtime')->default('laravel-ai');
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->string('reasoning')->nullable();
            $table->json('context')->nullable();
            $table->text('instructions')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('factory_conversations', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('factory_agents')->nullOnDelete();
            $table->foreignId('started_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('status')->default('open');
            $table->string('turn_status')->default('idle');
            $table->text('pending_input')->nullable();
            $table->text('turn_error')->nullable();
            $table->string('external_session_id')->nullable();
            $table->timestamps();
        });

        Schema::create('factory_work_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->string('conversation_id', 36)->nullable();
            $table->foreign('conversation_id')->references('id')->on('factory_conversations')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('factory_workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_item_id')->constrained('factory_work_items')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('factory_agents')->nullOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('pending');
            $table->json('definition')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('factory_step_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_run_id')->constrained('factory_workflow_runs')->cascadeOnDelete();
            $table->string('step_key');
            $table->string('type');
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->json('input')->nullable();
            $table->json('output')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['workflow_run_id', 'step_key']);
        });

        Schema::create('factory_tools', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('version');
            $table->json('contract')->nullable();
            $table->boolean('approved')->default(false);
            $table->timestamps();
            $table->unique(['name', 'version']);
        });

        Schema::create('factory_agent_tool', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('factory_agents')->cascadeOnDelete();
            $table->foreignId('tool_id')->constrained('factory_tools')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->unique(['agent_id', 'tool_id']);
        });

        Schema::create('factory_login_links', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('factory_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor');
            $table->string('kind');
            $table->string('subject')->nullable();
            $table->string('summary');
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['factory_id', 'id']);
        });

        Schema::create('factory_cron_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->string('name');
            $table->string('schedule');
            $table->text('prompt');
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
        });

        Schema::create('factory_cron_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cron_job_id')->constrained('factory_cron_jobs')->cascadeOnDelete();
            $table->string('slot');
            $table->foreignId('work_item_id')->nullable()->constrained('factory_work_items')->nullOnDelete();
            $table->string('status')->default('fired');
            $table->timestamp('fired_at')->useCurrent();
            $table->unique(['cron_job_id', 'slot']);
        });

        Schema::create('factory_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('factory_pages')->cascadeOnDelete();
            $table->string('kind')->default('page');
            $table->string('title');
            $table->longText('html')->nullable();
            $table->string('updated_by')->default('user');
            $table->timestamps();
        });

        // A one-off agent run spawned for a single task. Not a WorkflowRun: it has no WorkItem and no steps.
        Schema::create('factory_subagent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('parent_agent_id')->nullable()->constrained('factory_agents')->nullOnDelete();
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

        Schema::create('factory_tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('factory_agents')->nullOnDelete();
            // Ties a tool call to the subagent run that made it, so the executor can count calls and a person can read them back.
            $table->foreignId('subagent_run_id')->nullable()->constrained('factory_subagent_runs')->cascadeOnDelete();
            $table->string('conversation_id', 36)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tool');
            $table->string('status');
            $table->json('input')->nullable();
            $table->json('output')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['factory_id', 'id']);
        });

        Schema::create('factory_approval_requests', function (Blueprint $table) {
            $table->id();
            // An approval is bound to one exact action in one factory. A workflow step is optional context.
            $table->foreignId('factory_id')->nullable()->constrained('factory_instances')->cascadeOnDelete();
            $table->foreignId('step_run_id')->nullable()->constrained('factory_step_runs')->cascadeOnDelete();
            $table->string('key')->nullable()->index();
            $table->string('summary')->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('pending');
            $table->json('requested_action')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['factory_tool_calls', 'factory_subagent_runs', 'factory_pages', 'factory_cron_runs', 'factory_cron_jobs', 'factory_events', 'factory_login_links', 'factory_project_user', 'factory_agent_tool', 'factory_approval_requests', 'factory_tools', 'factory_step_runs', 'factory_workflow_runs', 'factory_work_items', 'factory_conversations', 'factory_agents', 'factory_instances', 'factory_projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
