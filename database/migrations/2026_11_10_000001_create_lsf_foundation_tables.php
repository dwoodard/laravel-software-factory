<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lsf_projects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('repository_url')->nullable();
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('lsf_project_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('lsf_projects')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
        });

        Schema::create('lsf_factories', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('project_id')->constrained('lsf_projects')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('mission')->nullable();
            $table->string('lifecycle')->default('persistent');
            $table->string('status')->default('active');
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'slug']);
        });

        Schema::create('lsf_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('lsf_factories')->cascadeOnDelete();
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

        Schema::create('lsf_conversations', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->foreignId('factory_id')->constrained('lsf_factories')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('lsf_agents')->nullOnDelete();
            $table->foreignId('started_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('status')->default('open');
            $table->string('turn_status')->default('idle');
            $table->text('pending_input')->nullable();
            $table->text('turn_error')->nullable();
            $table->timestamps();
        });

        Schema::create('lsf_work_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('lsf_factories')->cascadeOnDelete();
            $table->string('conversation_id', 36)->nullable();
            $table->foreign('conversation_id')->references('id')->on('lsf_conversations')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('lsf_workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_item_id')->constrained('lsf_work_items')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('lsf_agents')->nullOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('pending');
            $table->json('definition')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('lsf_step_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_run_id')->constrained('lsf_workflow_runs')->cascadeOnDelete();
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

        Schema::create('lsf_tools', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('version');
            $table->json('contract')->nullable();
            $table->boolean('approved')->default(false);
            $table->timestamps();
            $table->unique(['name', 'version']);
        });

        Schema::create('lsf_agent_tool', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('lsf_agents')->cascadeOnDelete();
            $table->foreignId('tool_id')->constrained('lsf_tools')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->unique(['agent_id', 'tool_id']);
        });

        Schema::create('lsf_login_links', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('factory_id')->constrained('lsf_factories')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('lsf_approval_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('step_run_id')->constrained('lsf_step_runs')->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('pending');
            $table->json('requested_action');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['lsf_login_links', 'lsf_project_user', 'lsf_agent_tool', 'lsf_approval_requests', 'lsf_tools', 'lsf_step_runs', 'lsf_workflow_runs', 'lsf_work_items', 'lsf_conversations', 'lsf_agents', 'lsf_factories', 'lsf_projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
