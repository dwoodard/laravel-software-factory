<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ties a tool call to the subagent run that made it, so the executor can count calls and a person can read them back.
        Schema::table('lsf_tool_calls', function (Blueprint $table) {
            $table->foreignId('subagent_run_id')->nullable()->after('agent_id')->constrained('lsf_subagent_runs')->cascadeOnDelete();
            $table->index('subagent_run_id');
        });
    }

    public function down(): void
    {
        Schema::table('lsf_tool_calls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subagent_run_id');
        });
    }
};
