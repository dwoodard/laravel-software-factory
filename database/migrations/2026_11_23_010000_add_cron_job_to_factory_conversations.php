<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The scheduled job a member's conversation belongs to. Every run of a job hands its work into the same conversation
     * with a member, so the member remembers what it did last time. null for every other conversation. It is a plain
     * number with no foreign key: the conversation outlives a deleted job, and a factory is removed table by table.
     */
    public function up(): void
    {
        Schema::table('factory_conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('cron_job_id')->nullable()->after('parent_conversation_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('factory_conversations', function (Blueprint $table) {
            $table->dropColumn('cron_job_id');
        });
    }
};
