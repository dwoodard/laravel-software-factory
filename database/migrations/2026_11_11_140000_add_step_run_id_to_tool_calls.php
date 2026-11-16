<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ties a tool call made during a workflow run to the step that made it, so a run's result can list what its agent did.
        Schema::table('factory_tool_calls', function (Blueprint $table) {
            $table->foreignId('step_run_id')->nullable()->after('subagent_run_id')->constrained('factory_step_runs')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('factory_tool_calls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('step_run_id');
        });
    }
};
