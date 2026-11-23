<?php

use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Tools added after an agent was created are not enabled for it. This gives every existing agent the two tools for team conversations, once. */
    public function up(): void
    {
        $agents = DB::table('factory_agents')->pluck('id');
        // A new install has no agents to fix, and registering tools here would pre-fill every fresh database.
        if ($agents->isEmpty()) {
            return;
        }

        ToolRegistry::sync();
        $tools = ToolDefinition::query()->whereIn('name', ['team_send', 'team_read'])->pluck('id');

        // Only adds missing rows. An agent that already has a tool, on or off, keeps its setting.
        foreach ($agents as $agent) {
            foreach ($tools as $tool) {
                DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $agent, 'tool_id' => $tool, 'enabled' => true]);
            }
        }
    }

    public function down(): void
    {
        // Left as it is: an agent may have been given or refused these tools by hand since.
    }
};
