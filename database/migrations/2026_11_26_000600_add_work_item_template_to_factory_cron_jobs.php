<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A scheduled job can carry a spec a person approved ahead of time. Each work item it fires is created with that spec,
     * ready, and runs the code-change pipeline. A job without one fires an item that reads and reports and changes nothing.
     */
    public function up(): void
    {
        Schema::table('factory_cron_jobs', function (Blueprint $table): void {
            $table->json('work_item_template')->nullable()->after('prompt');
            $table->foreignId('template_approved_by_user_id')->nullable()->after('work_item_template')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('factory_cron_jobs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('template_approved_by_user_id');
            $table->dropColumn('work_item_template');
        });
    }
};
