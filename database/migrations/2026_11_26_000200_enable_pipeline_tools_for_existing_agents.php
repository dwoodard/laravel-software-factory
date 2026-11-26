<?php

use App\Models\Agent;
use App\Models\ToolDefinition;
use App\Tools\ToolRegistry;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Tools added after an agent was created are not enabled for it. Every agent gets show_diff, which only reads, and an
     * agent with the reviewer duty gets judge_criterion, as a reviewer from the Dev team template now does.
     */
    public function up(): void
    {
        // A new install has no agents to fix, and registering tools here would pre-fill every fresh database.
        if (! Agent::query()->exists()) {
            return;
        }

        ToolRegistry::sync();
        $diff = ToolDefinition::query()->where('name', 'show_diff')->pluck('id');
        $judge = ToolDefinition::query()->where('name', 'judge_criterion')->pluck('id');

        // Only adds missing rows. An agent that already has the tool, on or off, keeps its setting.
        Agent::query()->each(function (Agent $agent) use ($diff, $judge) {
            $wanted = $agent->duty === 'reviewer' ? $diff->merge($judge) : $diff;
            $missing = $wanted->diff($agent->tools()->pluck('factory_tools.id'));
            $agent->tools()->attach($missing->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());
        });
    }

    public function down(): void
    {
        // Left as it is: an agent may have been given or refused these tools by hand since.
    }
};
