<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The template-change job: a capability a blueprint needs that takes code (a new harness of tools). It is drafted in
     * the meta-factory, built as a work item by the builder factory, reviewed and accepted by a person, landed into a draft
     * blueprint version once its tools are on this server, and activated by a person. Its steps are kept as it goes.
     */
    public function up(): void
    {
        Schema::create('factory_template_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meta_factory_id')->constrained('factory_instances')->cascadeOnDelete();
            $table->string('blueprint_key', 64);
            $table->string('title');
            $table->text('goal');
            // The tool names the change adds, and the blueprint agents that get them.
            $table->json('tools');
            $table->json('agents')->nullable();
            $table->foreignId('builder_factory_id')->nullable()->constrained('factory_instances')->nullOnDelete();
            $table->foreignId('work_item_id')->nullable()->constrained('factory_work_items')->nullOnDelete();
            // requested, building, in_review, accepted, rejected, landed, activated, abandoned
            $table->string('status', 16)->default('requested');
            $table->unsignedInteger('blueprint_version')->nullable();
            $table->json('steps')->nullable();
            $table->string('requested_by');
            $table->timestamps();
            $table->index(['meta_factory_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_template_changes');
    }
};
