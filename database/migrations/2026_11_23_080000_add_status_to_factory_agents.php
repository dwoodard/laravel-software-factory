<?php

use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Each agent's one-line status, which it sets itself with team_status. Existing agents are given the tool, once. */
    public function up(): void
    {
        Schema::table('factory_agents', function (Blueprint $table): void {
            $table->string('status_state', 20)->nullable();
            $table->string('status_text', 160)->nullable();
            $table->timestamp('status_at')->nullable();
        });

        $agents = DB::table('factory_agents')->pluck('id');
        // A new install has no agents to fix, and registering tools here would pre-fill every fresh database.
        if ($agents->isEmpty()) {
            return;
        }

        ToolRegistry::sync();
        $tool = ToolDefinition::query()->where('name', 'team_status')->value('id');
        foreach ($tool ? $agents : [] as $agent) {
            // Only adds a missing row. An agent that already has the tool, on or off, keeps its setting.
            DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $agent, 'tool_id' => $tool, 'enabled' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('factory_agents', fn (Blueprint $table) => $table->dropColumn(['status_state', 'status_text', 'status_at']));
    }
};
