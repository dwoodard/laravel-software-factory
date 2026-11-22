<?php

use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Tools added after an agent was created are not enabled for it. This gives every existing lead the team tools it is missing, once. */
    public function up(): void
    {
        $leads = DB::table('factory_agents')->where('role', 'lead')->pluck('id');
        // A new install has no leads to fix, and registering tools here would pre-fill every fresh database.
        if ($leads->isEmpty()) {
            return;
        }

        ToolRegistry::sync();
        $tools = ToolDefinition::query()->whereIn('name', ToolRegistry::TEAM)->pluck('id');

        // Only adds missing rows. A lead that already has a tool, on or off, keeps its setting.
        foreach ($leads as $lead) {
            foreach ($tools as $tool) {
                DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $lead, 'tool_id' => $tool, 'enabled' => true]);
            }
        }
    }

    public function down(): void
    {
        // Left as it is: a lead may have been given or refused these tools by hand since.
    }
};
