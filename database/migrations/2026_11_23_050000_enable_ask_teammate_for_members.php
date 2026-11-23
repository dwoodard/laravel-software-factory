<?php

use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Tools added after an agent was created are not enabled for it. This gives every existing member the tool for asking a teammate, once. */
    public function up(): void
    {
        $members = DB::table('factory_agents')->where('role', 'member')->pluck('id');
        // A new install has no members to fix, and registering tools here would pre-fill every fresh database.
        if ($members->isEmpty()) {
            return;
        }

        ToolRegistry::sync();
        $tools = ToolDefinition::query()->whereIn('name', ToolRegistry::MEMBER)->pluck('id');

        // Only adds missing rows. A member that already has the tool, on or off, keeps its setting.
        foreach ($members as $member) {
            foreach ($tools as $tool) {
                DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $member, 'tool_id' => $tool, 'enabled' => true]);
            }
        }
    }

    public function down(): void
    {
        // Left as it is: a member may have been given or refused the tool by hand since.
    }
};
