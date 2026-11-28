<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use App\Support\AgentPresets;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use Database\Factories\FactoryInstanceFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FactoryInstance extends Model implements ProjectScoped
{
    /** @use HasFactory<FactoryInstanceFactory> */
    use HasFactory, HasUuids;

    protected $table = 'factory_instances';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::deleting(fn (self $factory) => $factory->purge());
        self::deleted(function (self $factory): void {
            WorkingCopy::for($factory)->destroy();
            WorkingCopy::destroyAgentCopies($factory);
        });
    }

    /**
     * Remove everything a factory owns, table by table, before its own row goes. Leaving it to the database's cascades
     * fails once a factory has a team: MySQL stops a delete that cascades through more than 30 tables, and every agent,
     * folder and conversation adds to that count. Doing it here also removes the messages, which the database cannot reach.
     */
    public function purge(): void
    {
        DB::transaction(function () {
            $own = fn (string $table) => DB::table($table)->where('factory_id', $this->id);

            Conversation::forgetMessages(array_values($own('factory_conversations')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all()));

            $items = $own('factory_work_items')->pluck('id');
            $runs = DB::table('factory_workflow_runs')->whereIn('work_item_id', $items)->pluck('id');
            $steps = DB::table('factory_step_runs')->whereIn('workflow_run_id', $runs)->pluck('id');
            $agents = $own('factory_agents')->pluck('id');

            // Children first, and links between rows of the same table are cut before those rows go.
            // A template change this factory was building keeps its record in the meta-factory, without the link.
            DB::table('factory_template_changes')->where('builder_factory_id', $this->id)->update(['builder_factory_id' => null, 'work_item_id' => null]);
            $own('factory_tool_calls')->delete();
            DB::table('factory_approval_requests')->where('factory_id', $this->id)->orWhereIn('step_run_id', $steps)->delete();
            $own('factory_subagent_runs')->delete();
            DB::table('factory_cron_runs')->whereIn('cron_job_id', $own('factory_cron_jobs')->pluck('id'))->delete();
            $own('factory_cron_jobs')->delete();
            $own('factory_pages')->update(['parent_id' => null]);
            $own('factory_pages')->delete();
            $own('factory_change_sets')->delete();
            DB::table('factory_step_runs')->whereIn('id', $steps)->delete();
            DB::table('factory_workflow_runs')->whereIn('id', $runs)->delete();
            $own('factory_spec_feedback')->delete();
            DB::table('factory_work_item_criteria')->whereIn('work_item_id', $items)->delete();
            $own('factory_work_items')->delete();
            $rooms = $own('factory_rooms')->pluck('id');
            DB::table('factory_room_messages')->whereIn('room_id', $rooms)->delete();
            DB::table('factory_room_members')->whereIn('room_id', $rooms)->delete();
            $own('factory_rooms')->delete();
            $own('factory_conversations')->update(['parent_conversation_id' => null]);
            $own('factory_conversations')->delete();
            $own('factory_preferences')->delete();
            $own('factory_collection_records')->delete();
            $own('factory_collections')->delete();
            $own('factory_changes')->delete();
            DB::table('factory_mailbox')->where('from_factory_id', $this->id)->orWhere('to_factory_id', $this->id)->delete();
            DB::table('factory_template_changes')->where('meta_factory_id', $this->id)->delete();
            $own('factory_events')->delete();
            $own('factory_login_links')->delete();
            $own('factory_notifications')->delete();
            $own('factory_decisions')->delete();
            DB::table('factory_agent_tool')->whereIn('agent_id', $agents)->delete();
            $own('factory_agents')->delete();
        });
    }

    /**
     * Where the factory is in its life: empty (made from a blueprint, being prepared, runs no work until a person marks it
     * live) or running. A factory made by a person, or before stages existed, is running.
     */
    public function stage(): string
    {
        return data_get($this->settings, 'stage') === 'empty' ? 'empty' : 'running';
    }

    public function isRetired(): bool
    {
        return $this->status === 'archived';
    }

    /** Why this factory starts no work now, or null when it may. Conversations are not stopped by either. */
    public function runBlocker(): ?string
    {
        return match (true) {
            $this->isRetired() => 'This factory is retired, so it starts no work. A person restores it first.',
            $this->stage() === 'empty' => 'This factory is still empty: a person marks it live before it runs work. Prepare it in the meantime.',
            default => null,
        };
    }

    /** True for the server's meta-factory, the factory that builds and keeps the others. */
    public function isMeta(): bool
    {
        return data_get($this->settings, 'kind') === 'meta';
    }

    /**
     * The blueprint version this factory started from. A factory started from a template before blueprints existed is on
     * that template's version 1, which was seeded from the same template.
     *
     * @return array{key: string, version: int}|null
     */
    public function blueprint(): ?array
    {
        $from = data_get($this->settings, 'blueprint');
        $template = data_get($this->settings, 'template');

        return match (true) {
            is_array($from) && isset($from['key'], $from['version']) => ['key' => (string) $from['key'], 'version' => (int) $from['version']],
            is_string($template) && $template !== '' => ['key' => $template, 'version' => 1],
            default => null,
        };
    }

    /** @return HasMany<Room, $this> */
    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class, 'factory_id');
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

    /** @return HasMany<FactoryCollection, $this> */
    public function collections(): HasMany
    {
        return $this->hasMany(FactoryCollection::class, 'factory_id')->orderBy('id');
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
            // '*' is the core list, not every registered tool: a tool outside it starts off unless named in $extra.
            ->whereIn('name', [...(in_array('*', $defaults, true) ? ToolRegistry::CORE : $defaults), ...$extra])
            ->when(! $team, fn ($q) => $q->whereNotIn('name', array_diff([...ToolRegistry::TEAM, ...ToolRegistry::LEAD], $extra)))
            // The coding tools are never a default, even when the defaults are everything.
            ->whereNotIn('name', array_diff(ToolRegistry::OPT_IN, in_array('*', $defaults, true) ? [] : [...$defaults, ...$extra]))
            // Nor are the meta-factory's tools: only the meta blueprint switches them on, for its own team.
            ->whereNotIn('name', array_diff([...ToolRegistry::META, ...ToolRegistry::INTERFACE], $extra))
            ->pluck('id');
    }

    /** @return HasMany<FactoryEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(FactoryEvent::class, 'factory_id');
    }

    /** @return HasMany<Decision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(Decision::class, 'factory_id');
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
