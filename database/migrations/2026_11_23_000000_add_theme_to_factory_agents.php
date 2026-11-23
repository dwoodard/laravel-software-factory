<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each agent can have a color theme of its own, so a person can tell at a glance which agent they are on.
     * null means the agent has none and shows the factory's theme.
     */
    public function up(): void
    {
        Schema::table('factory_agents', function (Blueprint $table) {
            $table->string('theme', 32)->nullable()->after('lane');
        });
    }

    public function down(): void
    {
        Schema::table('factory_agents', function (Blueprint $table) {
            $table->dropColumn('theme');
        });
    }
};
