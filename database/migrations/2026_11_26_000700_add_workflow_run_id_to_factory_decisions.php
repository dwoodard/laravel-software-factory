<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A question the planner asks during a run pauses that run until the person answers it. */
    public function up(): void
    {
        Schema::table('factory_decisions', function (Blueprint $table): void {
            $table->foreignId('workflow_run_id')->nullable()->after('conversation_id')->constrained('factory_workflow_runs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('factory_decisions', fn (Blueprint $table) => $table->dropConstrainedForeignId('workflow_run_id'));
    }
};
