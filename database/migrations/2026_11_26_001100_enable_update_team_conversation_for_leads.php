<?php

use App\Models\Agent;
use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Tools added after an agent was created are not enabled for it. This gives every lead update_team_conversation, once. */
    public function up(): void
    {
        // A new install has no agents to fix, and registering tools here would pre-fill every fresh database.
        if (! Agent::query()->exists()) {
            return;
        }

        ToolRegistry::sync();
        $tool = ToolDefinition::query()->where('name', 'update_team_conversation')->pluck('id');

        // Only adds missing rows. A lead that already has the tool, on or off, keeps its setting.
        Agent::query()->where('role', Agent::LEAD)->each(function (Agent $lead) use ($tool) {
            $missing = $tool->diff($lead->tools()->pluck('factory_tools.id'));
            $lead->tools()->attach($missing->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());
        });
    }

    public function down(): void
    {
        // Left as it is: a lead may have been given or refused the tool by hand since.
    }
};
