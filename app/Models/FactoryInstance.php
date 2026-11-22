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
use Illuminate\Support\Collection;

final class FactoryInstance extends Model implements ProjectScoped
{
    /** @use HasFactory<FactoryInstanceFactory> */
    use HasFactory, HasUuids;

    protected $table = 'factory_instances';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // The database removes a factory's conversations with it, without running their own clean-up, so their messages go here.
        self::deleting(fn (self $factory) => Conversation::forgetMessages(array_values($factory->conversations()->pluck('id')->map(fn (mixed $id): string => (string) $id)->all())));
    }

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

    /** The agent a person talks to by default, and the one that runs work nobody named an agent for. */
    public function lead(): ?Agent
    {
        return $this->agents()->orderByRaw('role = ? desc', [Agent::LEAD])->orderBy('id')->first();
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
        $agent->tools()->sync($this->defaultToolIds($preset ? AgentPresets::get($preset)['tools'] ?? [] : [], team: $agent->isLead())->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());

        return $agent;
    }

    /**
     * The tools a new agent of this factory starts with. A member never gets the team tools. The lead gets them unless
     * the operator limited the defaults to a list that leaves them out.
     *
     * @param  list<string>  $extra  tool names to add when the defaults are a fixed list
     * @return Collection<int, int>
     */
    public function defaultToolIds(array $extra = [], bool $team = false): Collection
    {
        ToolRegistry::sync();
        $defaults = config('factory.default_tools');

        return ToolDefinition::query()
            ->when(! in_array('*', $defaults, true), fn ($q) => $q->whereIn('name', [...$defaults, ...$extra]))
            ->when(! $team, fn ($q) => $q->whereNotIn('name', ToolRegistry::TEAM))
            ->pluck('id');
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
