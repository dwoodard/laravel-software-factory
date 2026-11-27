<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The exact action a question gates, such as spinning up one factory. An operation that needs the person's yes finds
     * its question by this key, and a yes is used once: the key is cleared when the action goes ahead.
     */
    public function up(): void
    {
        Schema::table('factory_decisions', function (Blueprint $table): void {
            $table->string('action_key', 191)->nullable()->after('workflow_run_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('factory_decisions', function (Blueprint $table): void {
            $table->dropIndex(['action_key']);
            $table->dropColumn('action_key');
        });
    }
};
