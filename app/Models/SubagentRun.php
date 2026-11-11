<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $factory_id
 * @property int|null $parent_agent_id
 * @property string $spawned_by
 * @property string|null $conversation_id
 * @property int|null $user_id
 * @property string $prompt
 * @property string|null $instructions
 * @property string|null $model
 * @property list<string> $tools
 * @property int $max_tool_calls
 * @property int $timeout_seconds
 * @property string $status
 * @property string|null $limit
 * @property bool $partial
 * @property string|null $output
 * @property string|null $error
 * @property Carbon|null $deadline_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 *
 * One one-off agent run for a single task, spawned by an agent or a person. Distinct from WorkflowRun and StepRun.
 */
final class SubagentRun extends Model implements ProjectScoped
{
    public const ACTIVE = ['pending', 'running'];

    protected $table = 'factory_subagent_runs';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tools' => 'array',
            'partial' => 'boolean',
            'deadline_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return HasMany<ToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class, 'subagent_run_id');
    }

    /**
     * The run as the API and the settings popup show it.
     *
     * @return array<string, mixed>
     */
    public function view(bool $withCalls = false, bool $withPayloads = true): array
    {
        $view = [
            'id' => $this->id, 'status' => $this->status, 'prompt' => $this->prompt, 'spawned_by' => $this->spawned_by,
            'tools' => $this->tools, 'max_tool_calls' => $this->max_tool_calls, 'timeout_seconds' => $this->timeout_seconds,
            'limit' => $this->limit, 'partial' => $this->partial, 'output' => $this->output, 'error' => $this->error,
            'calls' => $this->getAttribute('tool_calls_count') ?? $this->toolCalls()->count(),
            'created_at' => $this->created_at?->toIso8601String(), 'started_at' => $this->started_at?->toIso8601String(), 'finished_at' => $this->finished_at?->toIso8601String(),
        ];

        if ($withCalls) {
            // What a tool read or returned can be anything the agent could reach, so only an owner sees it. Members see which tools ran.
            $columns = $withPayloads ? ['tool', 'status', 'input', 'output', 'error', 'duration_ms'] : ['tool', 'status', 'duration_ms'];
            $view['tool_calls'] = $this->toolCalls()->orderBy('id')->limit(100)->get($columns)->toArray();
        }

        return $view;
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return BelongsTo<Agent, $this> */
    public function parentAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'parent_agent_id');
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
