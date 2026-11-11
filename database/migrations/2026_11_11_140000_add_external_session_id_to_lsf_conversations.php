<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The id a CLI runtime (Codex) gives its own session, so the next turn can resume it. */
    public function up(): void
    {
        Schema::table('lsf_conversations', function (Blueprint $table) {
            $table->string('external_session_id')->nullable()->after('turn_error');
        });
    }

    public function down(): void
    {
        Schema::table('lsf_conversations', function (Blueprint $table) {
            $table->dropColumn('external_session_id');
        });
    }
};
