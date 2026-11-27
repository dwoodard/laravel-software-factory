<?php

use App\Models\Agent;
use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Tools added after an agent was created are not enabled for it. This gives every agent agent_identity, and every
     * agent that can ask the person a question team_withdraw, once.
     */
    public function up(): void
    {
        // A new install has no agents to fix, and registering tools here would pre-fill every fresh database.
        if (! Agent::query()->exists()) {
            return;
        }

        ToolRegistry::sync();
        $identity = ToolDefinition::query()->where('name', 'agent_identity')->pluck('id');
        $withdraw = ToolDefinition::query()->where('name', 'team_withdraw')->pluck('id');
        $ask = ToolDefinition::query()->where('name', 'ask_person')->value('id');

        // Only adds missing rows. An agent that already has the tool, on or off, keeps its setting.
        Agent::query()->each(function (Agent $agent) use ($identity, $withdraw, $ask) {
            $asks = $ask && $agent->tools()->wherePivot('enabled', true)->whereKey($ask)->exists();
            $wanted = $asks ? $identity->merge($withdraw) : $identity;
            $missing = $wanted->diff($agent->tools()->pluck('factory_tools.id'));
            $agent->tools()->attach($missing->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());
        });
    }

    public function down(): void
    {
        // Left as it is: an agent may have been given or refused these tools by hand since.
    }
};
