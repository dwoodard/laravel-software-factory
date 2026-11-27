<?php

namespace App\Operations;

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\BlueprintChange;
use App\Models\ChangeSet;
use App\Models\Conversation;
use App\Models\FactoryBlueprint;
use App\Models\FactoryChange;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\TemplateChange;
use App\Models\ToolDefinition;
use App\Services\Activity;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\Cost;
use App\Services\Notifier;
use App\Support\AgentPresets;
use App\Support\Blueprints;
use App\Tools\CollectionTool;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The operations of the meta-factory: the factory that builds and keeps the others. It keeps the blueprints new factories
 * start from, spins up factories, hires an owner agent for each running factory, and carries a change proven in one
 * factory back into its blueprint (a backport), so every new factory starts with it.
 *
 * Its reach is the factories in projects that share an owner with the meta-factory's own project. Agents draft and propose;
 * a person decides: activating a blueprint version, upgrading a factory and every agent action that changes another factory
 * wait for one.
 */
final class MetaFactory
{
    private function __construct(private readonly FactoryInstance $meta) {}

    public static function for(FactoryInstance $factory): self
    {
        if (! $factory->isMeta()) {
            throw new OperationException('denied', 'Only the meta-factory does this. Start one from the Meta-factory template.');
        }

        return new self($factory);
    }

    /** The server's meta-factory, when it has one. */
    public static function find(): ?FactoryInstance
    {
        return FactoryInstance::query()->where('settings->kind', 'meta')->first();
    }

    private function ops(): FactoryOperations
    {
        return FactoryOperations::for($this->meta);
    }

    // --- blueprints ----------------------------------------------------------------------------------------

    /** Start a new blueprint from a version of another, as a draft version 1. */
    public function blueprintClone(Actor $actor, string $from, string $key, string $name, ?string $description = null, ?string $reason = null): FactoryBlueprint
    {
        $source = Blueprints::find($from);
        $key = Str::slug($key);
        if ($key === '' || strlen($key) > 64) {
            throw new OperationException('invalid', 'A blueprint key is a short slug, such as notes-team.');
        }
        if (FactoryBlueprint::query()->where('key', $key)->exists()) {
            throw new OperationException('invalid', "A blueprint called \"{$key}\" exists. Change it with change_blueprint, or pick another key.");
        }
        $this->requireReason($actor, $reason);

        $blueprint = FactoryBlueprint::query()->create([
            'key' => $key, 'version' => 1, 'status' => 'draft', 'name' => Str::limit(trim($name) ?: $key, 255, ''), 'description' => $description ?? $source->description,
            'body' => $source->body, 'cloned_from_key' => $source->key, 'cloned_from_version' => $source->version, 'created_by' => $actor->label(),
        ]);
        $this->log($actor, $blueprint, 'clone', null, ['from' => $source->ref()], $reason);
        $this->ops()->record($actor, 'blueprint.cloned', "Blueprint {$blueprint->ref()} drafted from {$source->ref()}", "blueprint:{$key}");
        $this->waiting($blueprint, "Blueprint {$blueprint->ref()} drafted from {$source->ref()}, waiting for you to activate it.");

        return $blueprint;
    }

    /**
     * Start a new blueprint from a running factory, as a draft version 1: its mission, its lead's prompt, duty, list and
     * tools, and each member's name, lane, prompt, tools, duty, list, runtime and model, as they are now. Only the tools
     * an agent does not start with are kept, plus the reading tools a lead keeps. A person activates it.
     */
    public function blueprintCapture(Actor $actor, FactoryInstance $factory, string $key, string $name, ?string $description = null, ?string $reason = null): FactoryBlueprint
    {
        $key = Str::slug($key);
        if ($key === '' || strlen($key) > 64) {
            throw new OperationException('invalid', 'A blueprint key is a short slug, such as notes-team.');
        }
        if (FactoryBlueprint::query()->where('key', $key)->exists()) {
            throw new OperationException('invalid', "A blueprint called \"{$key}\" exists. Change it with change_blueprint, or pick another key.");
        }
        if ($factory->isMeta()) {
            throw new OperationException('invalid', 'The meta-factory has its own blueprint (meta). Capture a factory it keeps.');
        }
        $this->requireReason($actor, $reason);
        $lead = $factory->lead() ?? throw new OperationException('invalid', "{$factory->name} has no lead to capture.");

        $on = fn (Agent $a): array => $a->tools()->wherePivot('enabled', true)->pluck('name')->all();
        $extra = [...ToolRegistry::optional(), ...ToolRegistry::LEAD];
        $body = array_filter([
            'mission' => $factory->mission, 'runtime' => $lead->runtime, 'model' => $lead->model ?: config('factory.default_model'),
            'lead_duty' => $lead->duty, 'lead_instructions' => $lead->instructions, 'lead_list' => $lead->list(),
            'lead_tools' => array_values(array_intersect($on($lead), [...$extra, ...ToolRegistry::TEAM, ...(array) config('factory.team.lead_gives_up')])),
            'members' => $factory->agents()->where('role', Agent::MEMBER)->orderBy('id')->get()->map(fn (Agent $m): array => array_filter([
                'name' => $m->name, 'lane' => $m->lane, 'instructions' => $m->instructions, 'duty' => $m->duty, 'list' => $m->list(),
                'tools' => array_values(array_intersect($on($m), $extra)),
                'runtime' => $m->runtime !== $lead->runtime ? $m->runtime : null, 'model' => $m->model !== $lead->model ? $m->model : null,
            ], fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []))->all(),
        ], fn (mixed $v): bool => $v !== null && $v !== '');
        $body = Blueprints::validate($body);

        $blueprint = FactoryBlueprint::query()->create([
            'key' => $key, 'version' => 1, 'status' => 'draft', 'name' => Str::limit(trim($name) ?: $key, 255, ''),
            'description' => $description ?? "Captured from {$factory->name}.", 'body' => $body, 'created_by' => $actor->label(),
        ]);
        $this->log($actor, $blueprint, 'capture', null, ['from_factory' => $factory->name], $reason);
        $this->ops()->record($actor, 'blueprint.captured', "Blueprint {$blueprint->ref()} drafted from the running factory {$factory->name}", "blueprint:{$key}");
        $this->waiting($blueprint, "Blueprint {$blueprint->ref()} drafted from {$factory->name}, waiting for you to activate it.");

        return $blueprint;
    }

    /**
     * Draft the next version of a blueprint with some of its body replaced. The newest version is the base, so a chain of
     * drafts builds on itself. Nothing uses a draft until a person activates it.
     *
     * @param  array<string, mixed>  $changes  top-level body keys to replace, and optionally name and description
     * @param  array<string, mixed>|null  $source  where a backport came from, for the change log
     */
    public function blueprintChange(Actor $actor, string $key, array $changes, ?string $reason, string $kind = 'change', ?array $source = null): FactoryBlueprint
    {
        $this->requireReason($actor, $reason);
        $base = FactoryBlueprint::query()->where('key', $key)->orderByDesc('version')->first() ?? Blueprints::find($key);
        $meta = array_intersect_key($changes, array_flip(['name', 'description']));
        $body = Blueprints::validate(array_diff_key($changes, $meta) + $base->body);
        $diff = Blueprints::diff($base->body, $body);
        if ($diff['after'] === [] && $diff['before'] === [] && $meta === []) {
            throw new OperationException('invalid', "That is what {$base->ref()} already says. Nothing to change.");
        }

        $blueprint = DB::transaction(function () use ($actor, $key, $base, $body, $meta) {
            $version = (int) FactoryBlueprint::query()->where('key', $key)->lockForUpdate()->max('version') + 1;

            return FactoryBlueprint::query()->create([
                'key' => $key, 'version' => $version, 'status' => 'draft', 'name' => Str::limit(trim((string) ($meta['name'] ?? $base->name)), 255, ''),
                'description' => $meta['description'] ?? $base->description, 'body' => $body, 'created_by' => $actor->label(),
            ]);
        });
        $this->log($actor, $blueprint, $kind, $diff['before'], $diff['after'] + ($source ? ['source' => $source] : []), $reason);
        $what = $kind === 'backport' ? 'backported from '.($source['factory'] ?? 'a factory') : 'changed';
        $this->ops()->record($actor, "blueprint.{$kind}", "Blueprint {$blueprint->ref()} drafted, {$what}: ".implode(', ', array_keys($diff['after'] ?: $diff['before'] ?: $meta)), "blueprint:{$key}");
        $this->waiting($blueprint, "Blueprint {$blueprint->ref()} drafted ({$what}), waiting for you to activate it.");

        return $blueprint;
    }

    /**
     * A person makes a version the one new factories start from. The version that was active is retired. Running factories
     * do not change: each one moves to it only when a person upgrades it.
     */
    public function blueprintActivate(Actor $actor, string $key, int $version, ?string $reason = null): FactoryBlueprint
    {
        $this->human($actor, 'activates a blueprint');
        $blueprint = Blueprints::find($key, $version);
        if ($blueprint->status === 'active') {
            return $blueprint;
        }

        $previous = DB::transaction(function () use ($blueprint) {
            $previous = FactoryBlueprint::query()->where('key', $blueprint->key)->where('status', 'active')->lockForUpdate()->first();
            $previous?->update(['status' => 'retired']);
            $blueprint->update(['status' => 'active']);

            return $previous;
        });
        $previous && $this->log($actor, $previous, 'retire', null, ['replaced_by' => $blueprint->version], $reason);
        $this->log($actor, $blueprint, 'activate', $previous ? ['active' => $previous->version] : null, ['active' => $blueprint->version], $reason);
        TemplateChanges::for($this->meta)->activated($actor, $key, $version);
        $this->ops()->record($actor, 'blueprint.activated', "Blueprint {$blueprint->ref()} is active".($previous ? ", replacing v{$previous->version}" : ''), "blueprint:{$key}");

        return $blueprint;
    }

    /** A person retires a version. Retiring the active one leaves the blueprint with none, so no new factory starts from it. */
    public function blueprintRetire(Actor $actor, string $key, int $version, ?string $reason = null): FactoryBlueprint
    {
        $this->human($actor, 'retires a blueprint');
        $blueprint = Blueprints::find($key, $version);
        if ($blueprint->status === 'retired') {
            return $blueprint;
        }
        $blueprint->update(['status' => 'retired']);
        $this->log($actor, $blueprint, 'retire', ['status' => $blueprint->getOriginal('status')], ['status' => 'retired'], $reason);
        $this->ops()->record($actor, 'blueprint.retired', "Blueprint {$blueprint->ref()} retired", "blueprint:{$key}");

        return $blueprint;
    }

    /**
     * Every blueprint with its versions, newest first, and its change log, for the person deciding on them.
     *
     * @return list<array<string, mixed>>
     */
    public static function blueprintsView(): array
    {
        $by = [];
        foreach (array_reverse(Blueprints::all()) as $b) {
            $by[$b->key] ??= ['key' => $b->key, 'name' => $b->name, 'description' => $b->description, 'active' => null, 'versions' => [], 'changes' => Blueprints::changes($b->key, 30)];
            $by[$b->key]['versions'][] = ['version' => $b->version, 'status' => $b->status, 'name' => $b->name, 'created_by' => $b->created_by, 'at' => $b->created_at?->toIso8601String(), 'body' => $b->body,
                'cloned_from' => $b->cloned_from_key ? "{$b->cloned_from_key} v{$b->cloned_from_version}" : null];
            $b->status === 'active' && $by[$b->key]['active'] = $b->version;
        }
        ksort($by);

        return array_values($by);
    }

    /**
     * Where things stand, in one read: each blueprint with its active version, the drafts waiting for a person, and how
     * many factories run on it; each factory with its version, a newer one, its owner and today's spend; and what waits on
     * the person here. The lead answers "where do things stand" from this alone.
     *
     * @return array<string, mixed>
     */
    public function registry(): array
    {
        $factories = $this->factoryList();
        $blueprints = [];
        foreach (Blueprints::all() as $b) {
            $blueprints[$b->key] ??= ['key' => $b->key, 'name' => $b->name, 'active' => null, 'drafts' => [], 'factories' => count(array_filter($factories, fn (array $f): bool => ($f['blueprint']['key'] ?? null) === $b->key))];
            $b->status === 'active' && $blueprints[$b->key]['active'] = $b->version;
            $b->status === 'draft' && $blueprints[$b->key]['drafts'][] = $b->version;
            $blueprints[$b->key]['name'] = $b->name;
        }
        $byId = FactoryInstance::query()->whereIn('id', array_column($factories, 'id'))->get()->keyBy('id');

        return [
            'blueprints' => array_values($blueprints),
            'factories' => array_map(fn (array $f): array => array_intersect_key($f, array_flip(['id', 'name', 'project', 'stage', 'blueprint', 'newer_blueprint', 'owner']))
                + ['spent_today' => round(Cost::today($byId[$f['id']])['total'], 2)], $factories),
            'waiting_on_person' => [
                'approvals' => ApprovalRequest::query()->where('factory_id', $this->meta->id)->where('status', 'pending')->count(),
                'decisions' => $this->meta->decisions()->where('status', 'pending')->count(),
                'drafts' => array_sum(array_map(fn (array $b): int => count($b['drafts']), $blueprints)),
            ],
            'spent_today' => round(Cost::today($this->meta)['total'], 2),
        ];
    }

    /**
     * The keeper's list: each blueprint with its active version, its newest draft and how many factories run on it.
     *
     * @return list<array<string, mixed>>
     */
    public function blueprintList(): array
    {
        $open = TemplateChange::query()->where('meta_factory_id', $this->meta->id)->whereIn('status', ['requested', 'building', 'in_review', 'accepted'])->pluck('blueprint_key')->all();
        $factories = $this->factoryList();

        return array_values(array_map(function (array $b) use ($open, $factories): array {
            $behind = count(array_filter($factories, fn (array $f): bool => ($f['blueprint']['key'] ?? null) === $b['key'] && $f['newer_blueprint'] !== null));
            $active = $b['active'] ? Blueprints::find($b['key'], $b['active']) : null;

            return $b + [
                'newest' => max([$b['active'] ?? 0, ...$b['drafts']]),
                'harnesses' => $active ? count(array_filter(self::harnesses($active->body), fn (array $h): bool => $h['on'] !== [])) : 0,
                // Where it stands, the way the keeper reads it at a glance: a change being built, a draft waiting for a
                // person, factories on an older version, or in sync.
                'state' => match (true) {
                    in_array($b['key'], $open, true) => 'building',
                    $b['drafts'] !== [] => 'draft waiting',
                    $b['active'] === null => 'none active',
                    $behind > 0 => "{$behind} behind",
                    default => 'in sync',
                },
            ];
        }, (array) $this->registry()['blueprints']));
    }

    /**
     * One blueprint version as the focus pane shows it: what it is for, what it makes (agents, tools, duties, lists), the
     * factories running on it and its change log.
     *
     * @return array<string, mixed>
     */
    public function blueprintDetail(string $key, ?int $version = null): array
    {
        $b = Blueprints::find($key, $version);
        $body = $b->body;
        $members = $body['members'] ?? [];
        $tools = array_values(array_unique([...($body['lead_tools'] ?? []), ...array_merge(...array_map(fn (array $m): array => $m['tools'] ?? [], $members ?: [[]]))]));
        sort($tools);
        $running = array_values(array_filter($this->factoryList(), fn (array $f): bool => ($f['blueprint']['key'] ?? null) === $key));

        return [
            'key' => $b->key, 'version' => $b->version, 'status' => $b->status, 'name' => $b->name, 'description' => $b->description, 'created_by' => $b->created_by,
            'cloned_from' => $b->cloned_from_key ? "{$b->cloned_from_key} v{$b->cloned_from_version}" : null,
            'versions' => array_values(FactoryBlueprint::query()->where('key', $key)->orderByDesc('version')->get(['version', 'status'])->map(fn ($v) => ['version' => $v->version, 'status' => $v->status])->all()),
            'mission' => $body['mission'] ?? null, 'runtime' => $body['runtime'], 'model' => $body['model'],
            'agents' => [
                ['name' => 'Lead', 'role' => 'lead', 'duty' => $body['lead_duty'] ?? null, 'list' => $body['lead_list'] ?? null, 'tools' => $body['lead_tools'] ?? [], 'own_prompt' => isset($body['lead_instructions'])],
                ...array_map(fn (array $m): array => ['name' => $m['name'] ?? (isset($m['preset']) ? AgentPresets::all()[$m['preset']]['agent'] : 'Member'), 'role' => 'member', 'lane' => $m['lane'] ?? null,
                    'duty' => $m['duty'] ?? null, 'list' => $m['list'] ?? null, 'tools' => $m['tools'] ?? [], 'jobs' => $m['jobs'] ?? [], 'own_prompt' => isset($m['instructions']) || isset($m['preset'])], $members),
            ],
            'owner' => isset($body['owner']) ? ['lane' => $body['owner']['lane'] ?? null, 'list' => $body['owner']['list'] ?? null, 'tools' => $body['owner']['tools'] ?? []] : null,
            'counts' => ['agents' => 1 + count($members), 'tools' => count($tools), 'prompts' => (int) isset($body['lead_instructions']) + count(array_filter($members, fn (array $m): bool => isset($m['instructions']) || isset($m['preset']))),
                'factories' => count($running), 'changes' => BlueprintChange::query()->where('blueprint_key', $key)->count()],
            'running' => $running,
            'harnesses' => self::harnesses($body),
            'collections' => $body['collections'] ?? [],
            'template_changes' => TemplateChanges::for($this->meta)->list($key),
            'changes' => $this->changelog($key),
            'body' => $body,
        ];
    }

    /**
     * The harnesses a blueprint's team starts with: every tool group the platform has, how many of its tools there are,
     * and which agents have each one on. A group no agent has on starts off until someone turns it on.
     *
     * @param  array<string, mixed>  $body
     * @return list<array{group: string, key: ?string, about: ?string, tools: int, on: list<string>, agents: list<string>}>
     */
    public static function harnesses(array $body): array
    {
        $all = ToolRegistry::all();
        $defaults = (array) config('factory.default_tools');
        $wild = in_array('*', $defaults, true);
        $members = $body['members'] ?? [];
        // What a new agent starts with, as FactoryInstance::defaultToolIds gives it, then the tools the blueprint adds.
        $start = function (array $extra, bool $lead, array $off = []) use ($all, $defaults, $wild): array {
            $names = array_intersect(array_keys($all), [...($wild ? ToolRegistry::CORE : $defaults), ...$extra]);
            $names = array_diff($names, $lead ? [] : array_diff([...ToolRegistry::TEAM, ...ToolRegistry::LEAD], $extra));
            $names = array_diff($names, array_diff(ToolRegistry::OPT_IN, $wild ? [] : [...$defaults, ...$extra]), array_diff([...ToolRegistry::META, ...ToolRegistry::INTERFACE], $extra));

            $names = array_diff($names, array_diff(ToolRegistry::harnessTools($off), $extra));

            return array_values(array_unique([...$names, ...$extra]));
        };
        $lead = $start((array) ($body['lead_tools'] ?? []), true, (array) ($body['lead_harnesses_off'] ?? []));
        // A lead with members passes the work on and gives up its reading and subagent tools.
        $members && $lead = array_values(array_diff($lead, array_diff((array) config('factory.team.lead_gives_up'), (array) ($body['lead_tools'] ?? []))));
        $team = ['Lead' => $lead];
        foreach ($members as $i => $m) {
            $name = $m['name'] ?? (isset($m['preset']) ? AgentPresets::all()[$m['preset']]['agent'] : 'Member '.($i + 1));
            $team[$name] = $start([...(array) ($m['tools'] ?? []), ...(isset($m['preset']) ? (array) (AgentPresets::all()[$m['preset']]['tools'] ?? []) : [])], false, (array) ($m['harnesses_off'] ?? []));
        }

        $groups = [];
        foreach ($all as $name => $tool) {
            $g = $tool->group();
            $groups[$g] ??= ['group' => $g, 'key' => ToolRegistry::HARNESSES[$g]['key'] ?? null, 'about' => ToolRegistry::HARNESSES[$g]['about'] ?? null, 'tools' => 0, 'on' => [], 'agents' => []];
            $groups[$g]['tools']++;
            foreach ($team as $agent => $tools) {
                if (in_array($name, $tools, true)) {
                    in_array($name, $groups[$g]['on'], true) || $groups[$g]['on'][] = $name;
                    in_array($agent, $groups[$g]['agents'], true) || $groups[$g]['agents'][] = $agent;
                }
            }
        }

        // Each collection is a harness of its own, its four tools on for the lead.
        foreach ((array) ($body['collections'] ?? []) as $c) {
            $names = array_map(fn (string $a): string => "{$c['key']}_{$a}", CollectionTool::ACTIONS);
            $groups[$c['name']] = ['group' => $c['name'], 'key' => $c['key'], 'about' => $c['about'] ?? 'A collection: records whose fields the blueprint defines.', 'tools' => 4, 'on' => $names, 'agents' => ['Lead']];
        }

        return array_values($groups);
    }

    /**
     * A blueprint's change log as its Changelog tab tells it: each entry with a heading for what kind it is, and a landed
     * template change with the harness it added, who has it on at the start, and the files and lines of its accepted change.
     *
     * @return list<array<string, mixed>>
     */
    private function changelog(string $key): array
    {
        return array_map(function (array $c): array {
            $from = (int) data_get($c, 'after.source.template_change', 0);
            $change = $from ? TemplateChange::query()->with('workItem')->find($from) : null;
            $set = $change?->workItem ? ChangeSet::query()->where('work_item_id', $change->work_item_id)->where('status', 'accepted')->latest('id')->first() : null;
            // A direct change keeps its own commit and patch, as a change set does.
            $set ??= $change?->isDirect() ? new ChangeSet(['commit' => $change->commit, 'patch_path' => $change->patch_path, 'files' => $change->files, 'files_changed' => count($change->files ?? []),
                'insertions' => array_sum(array_column($change->files ?? [], 'insertions')), 'deletions' => array_sum(array_column($change->files ?? [], 'deletions'))]) : null;

            return $c + [
                // What a clone or a seed means, so the first entry explains where the blueprint came from.
                'explains' => match ($c['kind']) {
                    'clone' => 'This blueprint starts as an exact copy of '.data_get($c, 'after.from', 'its source').': the same team, tools, duties, lists and jobs. Nothing is added yet, so a factory spun up from it is the same as one from its source. Improvements land here as their own entries.',
                    'seed' => 'Version 1, seeded from the template that ships in code. Every change since lands here as its own entry, and the code is only ever its seed.',
                    default => null,
                },
                'heading' => match (true) {
                    $change !== null => 'New harness',
                    $c['kind'] === 'backport' => 'Backport from '.data_get($c, 'after.source.factory', 'a factory'),
                    default => ucfirst($c['kind']),
                },
                'harness' => $change ? ['id' => $change->id, 'title' => $change->title, 'goal' => $change->goal, 'tools' => $change->tools, 'agents' => $change->agents,
                    'commit' => $set?->commit ? substr((string) $set->commit, 0, 7) : null, 'files_changed' => $set?->files_changed, 'insertions' => $set?->insertions, 'deletions' => $set?->deletions,
                    'files' => $set ? self::patchFiles($set->patch_path, $set->files ?? []) : [], 'review' => $set && $change->builder ? "/factories/{$change->builder->uuid}?item={$set->work_item_id}" : null] : null,
            ];
        }, Blueprints::changes($key, 50));
    }

    /** How much of one file's diff a changelog entry carries, and of all its files together. */
    private const FILE_DIFF_CHARS = 6000;

    private const PATCH_CHARS = 60000;

    /**
     * An accepted change's files, each with what changed in it, from its stored patch: the changelog opens each file to
     * its own diff. A long diff is cut and says so; the whole patch stays with the change set.
     *
     * @param  list<array{path: string, insertions: int, deletions: int}>  $changed
     * @return list<array{path: string, insertions: int, deletions: int, diff: string}>
     */
    public static function patchFiles(?string $patchPath, array $changed): array
    {
        $patch = $patchPath && Storage::disk('local')->exists($patchPath) ? (string) Storage::disk('local')->get($patchPath) : '';
        $parts = [];
        foreach (preg_split('/^(?=diff --git )/m', $patch) ?: [] as $part) {
            if (preg_match('#^diff --git a/(\S+) b/(\S+)#', $part, $m)) {
                $parts[$m[2]] = $part;
            }
        }

        $budget = self::PATCH_CHARS;
        $files = [];
        foreach ($changed as $f) {
            $diff = (string) ($parts[$f['path']] ?? '');
            $cut = mb_substr($diff, 0, max(0, min(self::FILE_DIFF_CHARS, $budget)));
            $budget -= mb_strlen($cut);
            $files[] = ['path' => (string) $f['path'], 'insertions' => $f['insertions'], 'deletions' => $f['deletions'],
                'diff' => $cut.(mb_strlen($cut) < mb_strlen($diff) ? "\n… cut here; the whole patch is with the change." : '')];
        }

        return $files;
    }

    // --- factories -----------------------------------------------------------------------------------------

    /** @return Builder<Project> the projects the meta-factory reaches: those that share an owner with its own project */
    public function projects(): Builder
    {
        $owners = $this->meta->project->members()->wherePivot('role', 'owner')->pluck('users.id');

        return Project::query()->whereHas('members', fn ($q) => $q->whereIn('users.id', $owners)->where('factory_project_user.role', 'owner'));
    }

    /** @return Builder<FactoryInstance> */
    public function factories(): Builder
    {
        return FactoryInstance::query()->whereIn('project_id', $this->projects()->select('factory_projects.id'))->whereKeyNot($this->meta->id);
    }

    /** A factory the meta-factory reaches, by its id, uuid or name. A name two factories share is refused: give the id. */
    public function factoryFind(string|int $ref): FactoryInstance
    {
        $ref = trim((string) $ref);
        $found = $this->factories()->where(fn ($q) => ctype_digit($ref) ? $q->whereKey((int) $ref) : $q->where('uuid', $ref)->orWhere('name', $ref))->limit(2)->get();
        if ($found->count() > 1) {
            throw new OperationException('invalid', "Several factories are called \"{$ref}\". Give its id, as list_factories shows it.");
        }

        return $found->first() ?? throw new OperationException('not_found', "No factory \"{$ref}\" that this meta-factory reaches. Call list_factories to see them.");
    }

    /** @return list<array<string, mixed>> */
    public function factoryList(): array
    {
        $owners = $this->owners();

        return array_values($this->factories()->with('project:id,name')->orderBy('id')->get()->map(fn (FactoryInstance $f): array => [
            'id' => $f->id, 'uuid' => $f->uuid, 'name' => $f->name, 'project' => $f->project->name, 'status' => $f->status, 'stage' => $f->isRetired() ? 'retired' : $f->stage(), 'mission' => Str::limit((string) $f->mission, 200),
            'blueprint' => $f->blueprint(), 'newer_blueprint' => $this->newer($f), 'owner' => $owners[$f->id] ?? null,
        ])->all());
    }

    /**
     * What an owner needs to judge a factory: its team, its change log and its outcomes over the last 30 days.
     *
     * @return array<string, mixed>
     */
    public function factoryRead(FactoryInstance $factory): array
    {
        $since = now()->subDays(30);
        $items = $factory->workItems()->where('created_at', '>=', $since);
        $sets = ChangeSet::query()->where('factory_id', $factory->id)->where('created_at', '>=', $since)->whereIn('status', ['accepted', 'rejected'])->orderByDesc('id')->limit(20)->get();

        return [
            'factory' => ['id' => $factory->id, 'uuid' => $factory->uuid, 'name' => $factory->name, 'mission' => $factory->mission, 'status' => $factory->status, 'stage' => $factory->isRetired() ? 'retired' : $factory->stage(), 'blueprint' => $factory->blueprint(), 'newer_blueprint' => $this->newer($factory)],
            'team' => array_values($factory->agents()->orderByRaw('role = ? desc', [Agent::LEAD])->orderBy('id')->get()->map(fn (Agent $a): array => [
                'handle' => $a->handle, 'name' => $a->name, 'role' => $a->role, 'duty' => $a->duty, 'runtime' => $a->runtime, 'model' => $a->model, 'lane' => $a->lane,
                'prompt' => Str::limit((string) $a->instructions, 1500), 'tools' => $a->tools()->wherePivot('enabled', true)->pluck('name')->sort()->values()->all(),
            ])->all()),
            'changes' => array_map(fn (array $c): array => ['id' => $c['id'], 'kind' => $c['kind'], 'subject' => $c['subject_name'], 'reason' => $c['reason'], 'decided_by' => $c['decided_by'], 'at' => $c['at'],
                'before' => self::short($c['before']), 'after' => self::short($c['after'])], FactoryOperations::for($factory)->changes(30)),
            'outcomes' => [
                'since' => $since->toDateString(),
                'work_items' => (clone $items)->count(),
                'accepted' => (clone $items)->where('outcome', 'accepted')->count(),
                'rejected' => (clone $items)->where('outcome', 'rejected')->count(),
                'decided_changes' => array_values($sets->map(fn (ChangeSet $s): array => ['work_item_id' => $s->work_item_id, 'status' => $s->status, 'reason' => $s->decision_reason, 'category' => $s->getAttribute('reject_category')])->all()),
            ],
        ];
    }

    /**
     * Spin up a new factory from a blueprint's active version, in the meta-factory's project or another it reaches. An agent
     * needs a person's approval of exactly this, and the team is then applied in that person's name: their approval is
     * the choice of template that switches the team's tools on.
     */
    public function spinUp(Actor $actor, string $key, string $name, ?string $mission = null, ?int $projectId = null, ?Conversation $conversation = null): FactoryInstance
    {
        $blueprint = Blueprints::active($key) ?? throw new OperationException('invalid', "Blueprint \"{$key}\" has no active version. A person activates one first.");
        if ($key === 'meta') {
            throw new OperationException('invalid', 'There is one meta-factory per server. Spin up a factory from another blueprint.');
        }
        $project = $projectId ? ($this->projects()->whereKey($projectId)->first() ?? throw new OperationException('not_found', 'No such project that this meta-factory reaches.')) : $this->meta->project;
        // A name is optional: without one it is named after its blueprint.
        $name = trim($name) ?: $project->defaultFactoryName($blueprint->name);
        if (mb_strlen($name) > 255) {
            throw new OperationException('invalid', 'A factory name is at most 255 characters.');
        }

        // Human near the loop: the person says yes to this exact factory before it exists.
        $person = $this->ops()->requireDecision($actor, "meta.spin-up {$key} {$project->id} ".md5($name.'|'.$mission),
            "Approve spinning up the empty factory \"{$name}\" from {$blueprint->name} ({$blueprint->ref()}) in project {$project->name}?", $conversation);
        if ($project->roleOf($person) !== 'owner') {
            throw new OperationException('denied', "{$person->name} does not own project {$project->name}, so cannot start a factory there.");
        }

        // All of it or none: a team that fails halfway is not left behind. The approval was used before this, outside it (L4).
        $factory = DB::transaction(function () use ($project, $name, $mission, $blueprint, $person, $actor, $key) {
            $factory = $project->factories()->create([
                'name' => $name, 'slug' => $project->uniqueFactorySlug($name), 'mission' => trim((string) $mission) ?: ($blueprint->body['mission'] ?? null), 'lifecycle' => 'persistent',
                // Empty until a person marks it live: its owner prepares it first, and it runs no work before.
                'settings' => ['stage' => 'empty'],
            ]);
            $factory->createDefaultAgent();
            Activity::record($factory, 'factory.created', "Factory created by the meta-factory from {$blueprint->ref()}: {$factory->name}", $person, actor: $actor->label());
            FactoryOperations::for($factory)->templateApply(Actor::human($person), $key);

            return $factory;
        });
        $this->ops()->record($actor, 'meta.spun-up', "Factory {$factory->name} spun up from {$blueprint->ref()} in {$project->name}", "factory:{$factory->id}");
        $this->spinUpReport($actor, $factory->refresh(), $blueprint);

        return $factory->refresh();
    }

    /**
     * What the spin-up job reports, step by step, the way a person checks a new factory: the plan (which blueprint version),
     * init (its own working copy of the project, on its own branch), install (the project's setup check, when it has one)
     * and check (every agent's runtime is there and has its tools). No step calls a model, so a spin-up is free. The report
     * is kept on the factory and written as a page in the meta-factory.
     *
     * @return list<array{step: string, ok: bool, detail: string}>
     */
    public function spinUpReport(Actor $actor, FactoryInstance $factory, FactoryBlueprint $blueprint): array
    {
        $steps = [['step' => 'plan', 'ok' => true, 'detail' => "{$blueprint->name}, {$blueprint->ref()}".($blueprint->cloned_from_key ? ", cloned from {$blueprint->cloned_from_key} v{$blueprint->cloned_from_version}" : '')]];

        $copy = WorkingCopy::for($factory);
        try {
            $copy->prepare();
            $steps[] = ['step' => 'init', 'ok' => true, 'detail' => "Its own working copy of {$factory->project->name}, on branch {$copy->branch} at commit ".substr($copy->head(), 0, 7).'. The live checkout is never touched.'];
        } catch (\Throwable $e) {
            $steps[] = ['step' => 'init', 'ok' => false, 'detail' => 'No working copy yet: '.Str::limit($e->getMessage(), 200)];
        }

        $ops = FactoryOperations::for($factory);
        if (! isset($ops->checks()['setup'])) {
            $steps[] = ['step' => 'install', 'ok' => true, 'detail' => 'The project has no setup check, so nothing to install. A project owner sets one in Settings, Commands.'];
        } elseif (! $copy->exists()) {
            $steps[] = ['step' => 'install', 'ok' => false, 'detail' => 'Skipped: there is no working copy to install into.'];
        } else {
            $run = $ops->checkRun($actor->isAgent() ? Actor::system() : $actor, 'setup');
            $steps[] = ['step' => 'install', 'ok' => ($run['exit_code'] ?? 1) === 0, 'detail' => 'Setup check exit '.($run['exit_code'] ?? 'none').(($run['timed_out'] ?? false) ? ' (timed out)' : '')];
        }

        $runtimes = app(AgentRuntimeRegistry::class);
        $agents = $factory->agents()->orderBy('id')->get();
        $down = $agents->filter(fn (Agent $a) => ! $runtimes->for($a->runtime)->available())->pluck('handle')->all();
        $steps[] = ['step' => 'check', 'ok' => $down === [], 'detail' => $down === []
            ? 'Every agent is reachable: '.$agents->map(fn (Agent $a) => "{$a->handle} ({$a->runtime}, ".$a->tools()->wherePivot('enabled', true)->count().' tools)')->implode(', ').'.'
            : 'Not reachable: '.implode(', ', $down).'. Their runtime is not set up on this server (just doctor says how).'];

        $factory->update(['settings' => ['spin_up' => ['at' => now()->toIso8601String(), 'steps' => $steps]] + (array) $factory->settings]);
        $html = '<h1>Spin-up report: '.e($factory->name).'</h1><p>'.e(now()->toDayDateTimeString()).'. Empty, waiting for a person to mark it live. No step called a model, so it was free.</p><ul>'
            .implode('', array_map(fn (array $st) => '<li><strong>'.e($st['step']).'</strong> '.($st['ok'] ? 'ok' : 'needs a look').': '.e($st['detail']).'</li>', $steps)).'</ul>';
        $this->ops()->pageCreate($actor->isAgent() ? $actor : Actor::system(), ['title' => Str::limit("Spin-up report: {$factory->name}", 250, ''), 'html' => $html]);

        return $steps;
    }

    /**
     * A person moves a running factory to a newer version of its blueprint: the team gets the version's runtime and model,
     * each agent the blueprint names gets its prompt, lane, duty and tools, and a member it adds joins. Members the factory
     * added itself and its mission are kept. Each change is in the factory's change log, after a blueprint_upgrade row.
     *
     * @return array{from: int, to: int, changed: list<string>}
     */
    public function upgrade(Actor $actor, FactoryInstance $factory, ?int $version = null): array
    {
        $this->human($actor, 'upgrades a factory');
        $from = $factory->blueprint() ?? throw new OperationException('invalid', 'This factory did not start from a blueprint, so it has nothing to upgrade.');
        $target = $version !== null ? Blueprints::find($from['key'], $version) : (Blueprints::active($from['key']) ?? throw new OperationException('invalid', "Blueprint {$from['key']} has no active version."));
        if ($target->version <= $from['version']) {
            throw new OperationException('invalid', "This factory is on {$from['key']} v{$from['version']}. Pick a newer version.");
        }
        if ($target->status === 'draft') {
            throw new OperationException('invalid', 'A draft is not upgraded to. A person activates it first.');
        }

        return DB::transaction(fn () => $this->applyUpgrade($actor, $factory, $from, $target));
    }

    /**
     * @param  array{key: string, version: int}  $from
     * @return array{from: int, to: int, changed: list<string>}
     */
    private function applyUpgrade(Actor $actor, FactoryInstance $factory, array $from, FactoryBlueprint $target): array
    {
        $ops = FactoryOperations::for($factory);
        $body = $target->body;
        $why = "Upgraded from {$from['key']} v{$from['version']} to v{$target->version}";
        $runs = ['runtime' => $body['runtime'], 'provider' => null, 'model' => $body['model']];
        $changed = [];
        foreach ($factory->agents()->get() as $agent) {
            $ops->agentSettingsUpdate($actor, $agent, $runs + ['reason' => $why]);
        }
        $lead = $factory->lead();
        if ($lead) {
            isset($body['lead_instructions']) && $ops->agentSettingsUpdate($actor, $lead, ['instructions' => $body['lead_instructions'], 'reason' => $why]);
            isset($body['lead_duty']) && $ops->agentDutySet($actor, $lead, $body['lead_duty'], $why);
            if (filled($body['lead_tools'] ?? null)) {
                $on = DB::table('factory_agent_tool')->where('agent_id', $lead->id)->pluck('enabled', 'tool_id')->map(fn ($enabled): bool => (bool) $enabled)->all();
                foreach (ToolDefinition::query()->where('approved', true)->whereIn('name', $body['lead_tools'])->pluck('id') as $id) {
                    $on[$id] = true;
                }
                $ops->agentToolsSet($actor, $lead, $on, $why);
            }
        }
        foreach ($body['members'] as $spec) {
            $name = $spec['name'] ?? (isset($spec['preset']) ? AgentPresets::all()[$spec['preset']]['agent'] : null);
            $member = $factory->agents()->where('role', Agent::MEMBER)->where('name', $name)->first();
            if (! $member) {
                $member = $ops->teamAdd($actor, array_intersect_key($spec, array_flip(['name', 'lane', 'instructions', 'preset'])));
                $ops->teamUpdate($actor, $member, $runs + ['reason' => $why]);
                $changed[] = "added {$member->name}";
            } else {
                $settings = array_intersect_key($spec, array_flip(['lane', 'instructions']));
                $settings && $ops->teamUpdate($actor, $member, $settings + ['reason' => $why]);
            }
            filled($spec['tools'] ?? null) && $ops->teamUpdate($actor, $member, ['enable_tools' => $spec['tools'], 'reason' => $why]);
            isset($spec['duty']) && $ops->agentDutySet($actor, $member, $spec['duty'], $why);
            isset($spec['list']) && $ops->agentListSet($actor, $member, $spec['list']);
            isset($spec['jobs']) && $ops->agentJobsSet($actor, $member, $spec['jobs']);
            filled($spec['harnesses_off'] ?? null) && $ops->agentHarnessesOff($actor, $member, $spec['harnesses_off'], $spec['tools'] ?? [], $why);
        }
        $lead && isset($body['lead_list']) && $ops->agentListSet($actor, $lead, $body['lead_list']);
        $lead && filled($body['lead_harnesses_off'] ?? null) && $ops->agentHarnessesOff($actor, $lead, $body['lead_harnesses_off'], $body['lead_tools'] ?? [], $why);
        if (filled($body['collections'] ?? null)) {
            array_push($changed, ...Collections::for($factory)->apply($actor, $body['collections'], $why));
        }

        $factory->update(['settings' => ['blueprint' => ['key' => $from['key'], 'version' => $target->version]] + (array) $factory->settings]);
        $ops->blueprintUpgraded($actor, ['blueprint' => "{$from['key']} v{$from['version']}"], ['blueprint' => $target->ref()], $why);
        $ops->record($actor, 'factory.upgraded', $why.($changed ? ': '.implode(', ', $changed) : ''));

        return ['from' => $from['version'], 'to' => $target->version, 'changed' => $changed];
    }

    /**
     * Open a factory the meta-factory reaches: its address, and the person's open page goes there once.
     *
     * @return array{factory: string, url: string, stage: string}
     */
    public function open(Actor $actor, FactoryInstance $factory): array
    {
        $factory = $this->factoryFind($factory->id);
        $url = route('factory.show', $factory->uuid, false);
        $this->ops()->uiOpen($actor, $url, $factory->name);

        return ['factory' => $factory->name, 'url' => url($url), 'stage' => $factory->isRetired() ? 'retired' : $factory->stage()];
    }

    /**
     * Retire a running factory the meta-factory reaches: it starts no work and its scheduled jobs go off, and nothing is
     * deleted. An agent asks; a person approves exactly this, and it is done in their name. A person restores it.
     */
    public function retireFactory(Actor $actor, FactoryInstance $factory, string $reason, ?Conversation $conversation = null): void
    {
        $factory = $this->factoryFind($factory->id);
        if ($factory->isRetired()) {
            throw new OperationException('invalid', "{$factory->name} is retired already.");
        }
        $this->requireReason($actor, $reason);
        $person = $this->ops()->requireDecision($actor, "meta.retire {$factory->id}", "Approve retiring the factory \"{$factory->name}\"? {$reason}", $conversation);
        if ($factory->project->roleOf($person) !== 'owner') {
            throw new OperationException('denied', "{$person->name} does not own project {$factory->project->name}, so cannot retire a factory there.");
        }

        FactoryOperations::for($factory)->retire(Actor::human($person), $reason);
        $this->ops()->record($actor, 'meta.retired', "Factory {$factory->name} retired: {$reason}", "factory:{$factory->id}");
    }

    // --- owners --------------------------------------------------------------------------------------------

    /** @return array<int, string> owner agent handles by the id of the factory each owns */
    public function owners(): array
    {
        return $this->meta->agents()->whereNotNull('settings->owns_factory_id')->get()
            ->mapWithKeys(fn (Agent $a) => [(int) data_get($a->settings, 'owns_factory_id') => $a->handle])->all();
    }

    /** The factory an owner agent of this meta-factory owns. */
    public function ownedBy(Actor $actor): FactoryInstance
    {
        $agent = $actor->agent;
        $id = $agent && $agent->factory_id === $this->meta->id ? data_get($agent->settings, 'owns_factory_id') : null;

        return ($id ? $this->factories()->whereKey((int) $id)->first() : null)
            ?? throw new OperationException('denied', 'Only a factory owner does this, and only for the factory it owns.');
    }

    /**
     * The lead hires an owner for a running factory: a member of the meta-factory whose one job is that factory's
     * configuration. A person approves every hire. A factory has one owner.
     */
    public function ownerHire(Actor $actor, FactoryInstance $factory, ?string $reason = null): Agent
    {
        $factory = $this->factoryFind($factory->id);
        if ($actor->isAgent() && ! $actor->agent?->isLead()) {
            throw new OperationException('denied', 'Only the lead hires a factory owner.');
        }
        if (isset($this->owners()[$factory->id])) {
            throw new OperationException('invalid', "{$factory->name} has an owner: {$this->owners()[$factory->id]}.");
        }
        $template = (array) (Blueprints::active('meta')?->body['owner'] ?? throw new OperationException('invalid', 'The active meta blueprint has no owner section to hire from.'));
        $this->requireApproval($actor, "meta.owner {$factory->id}", "Hire an owner for factory {$factory->name}".($reason ? ": {$reason}" : ''));

        $owner = $this->ops()->teamAdd($actor, [
            'name' => Str::limit("Owner of {$factory->name}", 80, ''), 'lane' => $template['lane'] ?? null, 'instructions' => $template['instructions'],
        ]);
        $owner->update(['settings' => array_filter(['owns_factory_id' => $factory->id, 'list' => $template['list'] ?? null, 'jobs' => $template['jobs'] ?? null]) + (array) $owner->settings, 'runtime' => $this->meta->lead()->runtime ?? $owner->runtime, 'model' => $this->meta->lead()?->model]);
        $ids = ToolDefinition::query()->where('approved', true)->whereIn('name', array_diff((array) ($template['tools'] ?? []), ToolRegistry::TEAM))->pluck('id');
        $owner->tools()->syncWithoutDetaching($ids->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());
        filled($template['harnesses_off'] ?? null) && $this->ops()->agentHarnessesOff($actor, $owner, $template['harnesses_off'], (array) ($template['tools'] ?? []), 'An owner keeps only the harnesses it works with');
        $this->ops()->record($actor, 'meta.owner-hired', "{$owner->name} ({$owner->handle}) now owns {$factory->name}", "agent:{$owner->id}");
        FactoryOperations::for($factory)->record($actor, 'factory.owner', "The meta-factory gave this factory an owner: {$owner->name}");

        return $owner;
    }

    /**
     * An owner changes the factory it owns: its mission, or an agent's prompt, lane or model. A person approves that exact
     * change in the meta-factory first. It never grants a tool, a check or a budget, and never switches a runtime.
     *
     * @param  array<string, mixed>  $data  mission, or agent (a handle) with any of instructions, lane, model, provider, reasoning
     * @return array{factory: string, changed: list<string>}
     */
    public function factoryChange(Actor $actor, array $data, string $reason): array
    {
        $factory = $this->ownedBy($actor);
        $mission = isset($data['mission']) ? (string) $data['mission'] : null;
        $settings = array_filter(array_intersect_key($data, array_flip(['instructions', 'lane', 'model', 'provider', 'reasoning'])), fn ($v) => $v !== null);
        if ($mission === null && $settings === []) {
            throw new OperationException('invalid', 'Say what to change: mission, or an agent with instructions, lane or model.');
        }
        $target = null;
        if ($settings !== []) {
            $target = FactoryOperations::for($factory)->teamFind((string) ($data['agent'] ?? throw new OperationException('invalid', 'Name the agent to change by its handle, from read_factory.')));
        }
        $this->requireReason($actor, $reason);

        $key = "meta.factory-change {$factory->id} ".md5((string) json_encode([$mission, $target?->id, $settings]));
        $what = implode(', ', array_filter([$mission !== null ? 'its mission' : null, $target ? "{$target->handle}'s ".implode(', ', array_keys($settings)) : null]));
        $this->requireApproval($actor, $key, "Change {$factory->name}: {$what}. Why: ".Str::limit($reason, 120));

        $ops = FactoryOperations::for($factory);
        $mission !== null && $ops->missionSet($actor, $mission, $reason);
        $target && $ops->agentSettingsUpdate($actor, $target, $settings + ['reason' => $reason]);
        $this->ops()->record($actor, 'meta.factory-changed', "{$factory->name}: {$what}", "factory:{$factory->id}");

        return ['factory' => $factory->name, 'changed' => array_values(array_filter([$mission !== null ? 'mission' : null, ...array_map(fn ($k) => "{$target?->handle}.{$k}", array_keys($settings))]))];
    }

    /**
     * An owner carries changes from its factory's change log into the blueprint the factory started from, as a new draft
     * version. Only changes that mean the same in any factory travel: an agent's prompt, duty or tools. Checks and the
     * mission belong to one project, and a model is set for the whole team in a blueprint.
     *
     * @param  list<int>  $changeIds
     */
    public function backport(Actor $actor, array $changeIds, string $reason): FactoryBlueprint
    {
        $factory = $this->ownedBy($actor);
        $from = $factory->blueprint() ?? throw new OperationException('invalid', "{$factory->name} did not start from a blueprint, so there is nothing to backport into.");
        $changes = FactoryChange::query()->where('factory_id', $factory->id)->whereIn('id', $changeIds)->orderBy('id')->get();
        if ($changes->count() !== count(array_unique($changeIds)) || $changes->isEmpty()) {
            throw new OperationException('not_found', 'Name changes from your factory\'s change log, by id from read_factory.');
        }

        $body = $this->newestBody($from['key']);
        foreach ($changes as $change) {
            $refuse = match ($change->kind) {
                'checks', 'mission' => "change {$change->id} ({$change->kind}) belongs to this one project, not to every factory",
                'model' => "change {$change->id} sets one agent's model; a blueprint has one model for the whole team, so propose that with the keeper",
                'prompt', 'duty', 'tools' => null,
                default => "change {$change->id} ({$change->kind}) cannot be backported",
            };
            $refuse && throw new OperationException('invalid', ucfirst($refuse).'.');

            $agent = str_starts_with($change->subject, 'agent:') ? $factory->agents()->whereKey((int) substr($change->subject, 6))->first() : null;
            if (! $agent) {
                throw new OperationException('invalid', "Change {$change->id} is about an agent that is gone.");
            }
            $after = (array) $change->after;
            if ($agent->isLead()) {
                match ($change->kind) {
                    'prompt' => $body['lead_instructions'] = (string) ($after['instructions'] ?? ''),
                    'duty' => $body['lead_duty'] = (string) ($after['duty'] ?? 'none'),
                    'tools' => $body['lead_tools'] = array_values(array_intersect((array) ($after['enabled'] ?? []), [...ToolRegistry::optional(), ...ToolRegistry::LEAD, ...ToolRegistry::TEAM])),
                };

                continue;
            }
            $i = array_search($agent->name, array_map(fn (array $m): ?string => $m['name'] ?? (isset($m['preset']) ? AgentPresets::all()[$m['preset']]['agent'] : null), $body['members']), true);
            if ($i === false) {
                throw new OperationException('invalid', "Change {$change->id} is about {$agent->name}, who is not in blueprint {$from['key']}. Ask the keeper to add the member with change_blueprint.");
            }
            match ($change->kind) {
                'prompt' => $body['members'][$i]['instructions'] = (string) ($after['instructions'] ?? ''),
                'duty' => $body['members'][$i]['duty'] = (string) ($after['duty'] ?? 'none'),
                'tools' => $body['members'][$i]['tools'] = array_values(array_diff((array) ($after['enabled'] ?? []), ToolRegistry::TEAM)),
            };
        }

        return $this->blueprintChange($actor, $from['key'], $body, $reason, 'backport', ['factory' => $factory->name, 'factory_id' => $factory->id, 'changes' => $changes->pluck('id')->all()]);
    }

    // --- helpers -------------------------------------------------------------------------------------------

    /**
     * The body of a blueprint's newest version, the base every change builds on, so a chain of drafts builds on itself.
     *
     * @return array<string, mixed>
     */
    public function newestBody(string $key): array
    {
        return (FactoryBlueprint::query()->where('key', $key)->orderByDesc('version')->first() ?? Blueprints::find($key))->body;
    }

    /** The newest active version of a factory's blueprint, when it is newer than the one the factory is on. */
    private function newer(FactoryInstance $factory): ?int
    {
        $from = $factory->blueprint();
        $active = $from ? Blueprints::active($from['key']) : null;

        return $active && $active->version > $from['version'] ? $active->version : null;
    }

    /** Agents need a person's approval, asked in the meta-factory, where its person decides. */
    private function requireApproval(Actor $actor, string $key, string $summary): void
    {
        $this->ops()->requireApproval($actor, $key, $summary);
    }

    private function human(Actor $actor, string $what): void
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', "Only a person {$what}.");
        }
    }

    private function requireReason(Actor $actor, ?string $reason): void
    {
        if ($actor->isAgent() && trim((string) $reason) === '') {
            throw new OperationException('invalid', 'This is written in a change log, so say why in reason: one line a person can check.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Actor $actor, FactoryBlueprint $blueprint, string $kind, ?array $before, ?array $after, ?string $reason): void
    {
        BlueprintChange::query()->create([
            'blueprint_key' => $blueprint->key, 'version' => $blueprint->version, 'kind' => $kind, 'before' => $before, 'after' => $after,
            'reason' => trim((string) $reason) ?: null, 'decided_by' => $actor->label(), 'user_id' => $actor->user?->id,
        ]);
    }

    private function waiting(FactoryBlueprint $blueprint, string $line): void
    {
        Notifier::notify($this->meta, 'blueprint', $line);
    }

    /** A change log value cut to fit a tool result. */
    private static function short(mixed $value): mixed
    {
        return is_array($value) ? array_map(fn ($v) => is_string($v) ? Str::limit($v, 600) : $v, $value) : $value;
    }
}
