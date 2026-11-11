<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class Agent extends Model implements ProjectScoped
{
    /** @use HasFactory<AgentFactory> */
    use HasFactory;

    protected $table = 'factory_agents';

    protected $guarded = ['id'];

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return BelongsToMany<ToolDefinition, $this> */
    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(ToolDefinition::class, 'factory_agent_tool', 'agent_id', 'tool_id')->withPivot('enabled');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'context' => 'array',
        ];
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
