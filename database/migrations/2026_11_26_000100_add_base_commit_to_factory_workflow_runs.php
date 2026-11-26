<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The commit a run's own working copy started from, so its change is the diff from there. */
    public function up(): void
    {
        Schema::table('factory_workflow_runs', function (Blueprint $table): void {
            $table->string('base_commit', 40)->nullable()->after('definition');
        });
    }

    public function down(): void
    {
        Schema::table('factory_workflow_runs', fn (Blueprint $table) => $table->dropColumn('base_commit'));
    }
};
