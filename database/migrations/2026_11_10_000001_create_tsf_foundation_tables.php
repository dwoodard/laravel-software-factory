<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tsf_projects', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('repository_url')->nullable();
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('tsf_factories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('tsf_projects')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->text('mission')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'slug']);
        });

        Schema::create('tsf_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('tsf_factories')->cascadeOnDelete();
            $table->string('name');
            $table->string('runtime')->default('laravel-ai');
            $table->string('model')->nullable();
            $table->text('instructions')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('tsf_work_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factory_id')->constrained('tsf_factories')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('tsf_workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_item_id')->constrained('tsf_work_items')->cascadeOnDelete();
            $table->string('status')->default('pending');
            $table->json('definition')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tsf_step_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_run_id')->constrained('tsf_workflow_runs')->cascadeOnDelete();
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

        Schema::create('tsf_tools', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('version');
            $table->json('contract')->nullable();
            $table->boolean('approved')->default(false);
            $table->timestamps();
            $table->unique(['name', 'version']);
        });

        Schema::create('tsf_approval_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('step_run_id')->constrained('tsf_step_runs')->cascadeOnDelete();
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
        foreach (['tsf_approval_requests', 'tsf_tools', 'tsf_step_runs', 'tsf_workflow_runs', 'tsf_work_items', 'tsf_agents', 'tsf_factories', 'tsf_projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
