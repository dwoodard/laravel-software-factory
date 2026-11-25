<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A work item's definition of done: the goal in the requester's words, what it may and may not touch, and the
     * criteria a run is graded against. Only a ready spec lets a run use coding tools. `status` stays the execution status.
     */
    public function up(): void
    {
        Schema::table('factory_work_items', function (Blueprint $table): void {
            $table->text('goal')->nullable()->after('description');
            $table->json('scope')->nullable()->after('goal');
            $table->string('spec_status')->default('none')->after('scope');
            $table->foreignId('spec_approved_by_user_id')->nullable()->after('spec_status')->constrained('users')->nullOnDelete();
            $table->string('source')->default('person')->after('spec_approved_by_user_id');
            $table->string('outcome')->nullable()->after('status');
            $table->text('outcome_reason')->nullable()->after('outcome');
            $table->timestamp('outcome_at')->nullable()->after('outcome_reason');
        });

        Schema::create('factory_work_item_criteria', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_item_id')->constrained('factory_work_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('text', 500);
            $table->string('kind');
            $table->string('check_name', 32)->nullable();
            $table->string('check_arg', 120)->nullable();
            $table->json('files')->nullable();
            $table->string('status')->default('unknown');
            $table->text('detail')->nullable();
            $table->timestamp('evaluated_at')->nullable();
            $table->timestamps();
            $table->index(['work_item_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_work_item_criteria');
        Schema::table('factory_work_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('spec_approved_by_user_id');
            $table->dropColumn(['goal', 'scope', 'spec_status', 'source', 'outcome', 'outcome_reason', 'outcome_at']);
        });
    }
};
