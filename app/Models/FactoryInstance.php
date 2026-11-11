<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use App\Support\AgentPresets;
use App\Tools\ToolRegistry;
use Database\Factories\FactoryInstanceFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class FactoryInstance extends Model implements ProjectScoped
{
    /** @use HasFactory<FactoryInstanceFactory> */
    use HasFactory, HasUuids;

    protected $table = 'factory_instances';

    protected $guarded = ['id'];

    /** @return HasMany<Agent, $this> */
    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class, 'factory_id');
    }

    /** @return HasMany<WorkItem, $this> */
    public function workItems(): HasMany
    {
        return $this->hasMany(WorkItem::class, 'factory_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    public function owningProject(): Project
    {
        return $this->project;
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'factory_id');
    }

    /** Give a new factory an agent built from the configured defaults, or from a preset's agent and prompt. */
    public function createDefaultAgent(?string $preset = null): Agent
    {
        ToolRegistry::sync();
        $values = config('factory.default_agent');

        if ($preset) {
            $values['name'] = AgentPresets::get($preset)['agent'];
            $values['instructions'] = AgentPresets::get($preset)['instructions'];
        }

        $agent = $this->agents()->create($values);
        $agent->tools()->sync(
            ToolDefinition::query()->when(! in_array('*', config('factory.default_tools'), true), fn ($q) => $q->whereIn('name', [...config('factory.default_tools'), ...($preset ? AgentPresets::get($preset)['tools'] ?? [] : [])]))->pluck('id')->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all()
        );

        return $agent;
    }

    /** @return HasMany<FactoryEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(FactoryEvent::class, 'factory_id');
    }

    /** @return HasMany<CronJob, $this> */
    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class, 'factory_id');
    }

    /** @return HasMany<Page, $this> */
    public function pages(): HasMany
    {
        return $this->hasMany(Page::class, 'factory_id');
    }

    /** @return HasMany<SubagentRun, $this> */
    public function subagentRuns(): HasMany
    {
        return $this->hasMany(SubagentRun::class, 'factory_id');
    }
}
