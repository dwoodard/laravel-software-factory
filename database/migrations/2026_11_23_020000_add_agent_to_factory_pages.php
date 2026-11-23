<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The agent that made a page, so a member's pages can be listed as its own. null for a page a person made, or one
     * made before this was recorded. It is a plain number with no foreign key: a page outlives a removed member.
     */
    public function up(): void
    {
        Schema::table('factory_pages', function (Blueprint $table) {
            $table->unsignedBigInteger('agent_id')->nullable()->after('factory_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('factory_pages', function (Blueprint $table) {
            $table->dropColumn('agent_id');
        });
    }
};
