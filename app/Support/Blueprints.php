<?php

namespace App\Support;

use App\FactoryJobs\JobCatalog;
use App\Models\Agent;
use App\Models\BlueprintChange;
use App\Models\FactoryBlueprint;
use App\Models\ToolDefinition;
use App\Operations\Collections;
use App\Operations\OperationException;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\DB;

/**
 * The blueprints new factories start from, as data. Version 1 of each is seeded from the templates in code the first time
 * it is asked for, so a fresh server has them without a seeder; after that the code is only the seed. Reading is here;
 * every change goes through the meta-factory's operations.
 */
final class Blueprints
{
    /** What a blueprint body may say, and nothing else. */
    public const BODY_KEYS = ['mission', 'runtime', 'model', 'lead_duty', 'lead_instructions', 'lead_tools', 'lead_list', 'lead_harnesses_off', 'owner', 'members', 'collections'];

    public const MEMBER_KEYS = ['name', 'lane', 'instructions', 'tools', 'duty', 'preset', 'list', 'jobs', 'harnesses_off', 'runtime', 'model'];

    /** Seed version 1 of every template in code that has no blueprint yet. Safe to call again, and from two workers at once. */
    public static function seed(): void
    {
        $known = FactoryBlueprint::query()->distinct()->pluck('key')->all();
        foreach (FactoryTemplates::all() as $key => $template) {
            if (in_array($key, $known, true)) {
                continue;
            }
            // Stored in the same shape every later version is, so comparing versions shows only real changes.
            $body = self::validate(array_intersect_key($template, array_flip(self::BODY_KEYS)));
            $inserted = DB::table('factory_blueprints')->insertOrIgnore([
                'key' => $key, 'version' => 1, 'status' => 'active', 'name' => $template['name'], 'description' => $template['description'],
                'body' => json_encode($body), 'created_by' => 'system', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $inserted && BlueprintChange::query()->create(['blueprint_key' => $key, 'version' => 1, 'kind' => 'seed', 'after' => $body, 'reason' => 'Seeded from the template in code.', 'decided_by' => 'system']);
        }
    }

    /** @return list<FactoryBlueprint> every version of every blueprint, by key then version */
    public static function all(): array
    {
        self::seed();

        return array_values(FactoryBlueprint::query()->orderBy('key')->orderBy('version')->get()->all());
    }

    public static function active(string $key): ?FactoryBlueprint
    {
        self::seed();

        return FactoryBlueprint::query()->where('key', $key)->where('status', 'active')->first();
    }

    /** A version of a blueprint, or its active one, or its newest when none is active. */
    public static function find(string $key, ?int $version = null): FactoryBlueprint
    {
        self::seed();
        $q = FactoryBlueprint::query()->where('key', $key);

        return ($version !== null ? $q->where('version', $version)->first() : ((clone $q)->where('status', 'active')->first() ?? $q->orderByDesc('version')->first()))
            ?? throw new OperationException('not_found', "No blueprint \"{$key}\"".($version !== null ? " version {$version}" : '').'. Call list_blueprints to see them.');
    }

    /** @return list<string> keys with an active version, the ones a factory can start from */
    public static function activeKeys(): array
    {
        self::seed();

        return array_values(FactoryBlueprint::query()->where('status', 'active')->orderBy('key')->pluck('key')->all());
    }

    /** @return list<array<string, mixed>> a blueprint's change log, newest first */
    public static function changes(string $key, int $limit = 50): array
    {
        return array_values(BlueprintChange::query()->where('blueprint_key', $key)->latest('id')->limit($limit)->get()->map(fn (BlueprintChange $c): array => [
            'id' => $c->id, 'version' => $c->version, 'kind' => $c->kind, 'before' => $c->before, 'after' => $c->after, 'reason' => $c->reason,
            'decided_by' => $c->decided_by, 'at' => $c->created_at?->toIso8601String(),
        ])->all());
    }

    /**
     * A body as it may be stored: only the known keys, each checked. Refuses what would not start a working team.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function validate(array $body): array
    {
        if ($unknown = array_diff(array_keys($body), self::BODY_KEYS)) {
            throw new OperationException('invalid', 'A blueprint does not have: '.implode(', ', $unknown).'. It has: '.implode(', ', self::BODY_KEYS).'.');
        }
        $text = function (mixed $value, string $what, int $max, bool $required = false): ?string {
            if ($value === null || $value === '') {
                return $required ? throw new OperationException('invalid', "A blueprint needs {$what}.") : null;
            }
            if (! is_string($value) || mb_strlen($value) > $max) {
                throw new OperationException('invalid', ucfirst($what)." is text of at most {$max} characters.");
            }

            return trim($value);
        };

        $body['mission'] = $text($body['mission'] ?? null, 'a mission', 2000);
        $body['runtime'] = $text($body['runtime'] ?? null, 'a runtime', 32, true);
        if (! in_array($body['runtime'], AgentRuntimeRegistry::names(), true)) {
            throw new OperationException('invalid', 'A runtime is one of: '.implode(', ', AgentRuntimeRegistry::names()).'.');
        }
        $body['model'] = $text($body['model'] ?? null, 'a model', 120, true);
        isset($body['lead_duty']) && self::duty($body['lead_duty']);
        isset($body['lead_instructions']) && $body['lead_instructions'] = $text($body['lead_instructions'], 'the lead\'s prompt', 20000);
        // Each collection brings its own tools, on for the lead when a factory gets it. The old shared tools are dropped.
        isset($body['collections']) && $body['collections'] = Collections::define($body['collections']) ?: null;
        isset($body['lead_tools']) && $body['lead_tools'] = self::tools(array_values(array_diff((array) $body['lead_tools'], Collections::LEGACY_TOOLS)), lead: true);
        isset($body['lead_list']) && $body['lead_list'] = self::list($body['lead_list']);
        isset($body['lead_harnesses_off']) && $body['lead_harnesses_off'] = self::harnessesOff($body['lead_harnesses_off']);

        if (isset($body['owner'])) {
            $owner = (array) $body['owner'];
            $body['owner'] = array_filter(['lane' => $text($owner['lane'] ?? null, "the owner's lane", 500), 'instructions' => $text($owner['instructions'] ?? null, "the owner's prompt", 20000, true), 'tools' => self::tools($owner['tools'] ?? []),
                'list' => isset($owner['list']) ? self::list($owner['list']) : null, 'jobs' => isset($owner['jobs']) ? self::jobs($owner['jobs']) : null,
                'harnesses_off' => isset($owner['harnesses_off']) ? self::harnessesOff($owner['harnesses_off']) : null], fn (mixed $v): bool => $v !== null);
        }

        $members = $body['members'] ?? [];
        $max = (int) config('factory.team.max_members');
        if (! is_array($members) || ! array_is_list($members) || count($members) > $max) {
            throw new OperationException('invalid', "Members is a list of at most {$max}.");
        }
        $body['members'] = array_map(function (mixed $m) use ($text): array {
            $m = (array) $m;
            if ($unknown = array_diff(array_keys($m), self::MEMBER_KEYS)) {
                throw new OperationException('invalid', 'A member does not have: '.implode(', ', $unknown).'. It has: '.implode(', ', self::MEMBER_KEYS).'.');
            }
            // A member may run on its own runtime and model; without them it runs on the team's.
            $runtime = $text($m['runtime'] ?? null, "a member's runtime", 32);
            if ($runtime !== null && ! in_array($runtime, AgentRuntimeRegistry::names(), true)) {
                throw new OperationException('invalid', 'A runtime is one of: '.implode(', ', AgentRuntimeRegistry::names()).'.');
            }
            if (isset($m['preset']) && ! array_key_exists($m['preset'], AgentPresets::all())) {
                throw new OperationException('invalid', 'Unknown preset. Use one of: '.implode(', ', array_keys(AgentPresets::all())).'.');
            }

            return array_filter([
                'name' => $text($m['name'] ?? null, "a member's name", 80, ! isset($m['preset'])), 'lane' => $text($m['lane'] ?? null, "a member's lane", 500),
                'instructions' => $text($m['instructions'] ?? null, "a member's prompt", 20000), 'tools' => isset($m['tools']) ? self::tools($m['tools']) : null,
                'duty' => isset($m['duty']) ? self::duty($m['duty']) : null, 'preset' => $m['preset'] ?? null, 'list' => isset($m['list']) ? self::list($m['list']) : null, 'jobs' => isset($m['jobs']) ? self::jobs($m['jobs']) : null,
                'harnesses_off' => isset($m['harnesses_off']) ? self::harnessesOff($m['harnesses_off']) : null,
                'runtime' => $runtime, 'model' => $text($m['model'] ?? null, "a member's model", 120),
            ], fn (mixed $v): bool => $v !== null && $v !== []);
        }, $members);

        return array_filter($body, fn (mixed $v): bool => $v !== null);
    }

    /** @return list<string> */
    private static function tools(mixed $tools, bool $lead = false): array
    {
        if (! is_array($tools) || ! array_is_list($tools)) {
            throw new OperationException('invalid', 'Tools are a list of tool names.');
        }
        $tools = array_values(array_unique(array_map('strval', $tools)));
        ToolRegistry::sync();
        if ($unknown = array_diff($tools, ToolDefinition::query()->where('approved', true)->whereIn('name', $tools)->pluck('name')->all())) {
            throw new OperationException('invalid', 'Unknown tools: '.implode(', ', $unknown).'.');
        }
        if (! $lead && ($team = array_intersect($tools, ToolRegistry::TEAM))) {
            throw new OperationException('invalid', 'A member cannot have the team tools: '.implode(', ', $team).'.');
        }

        return $tools;
    }

    /** @return list<string> */
    private static function jobs(mixed $jobs): array
    {
        $known = array_keys(JobCatalog::all());
        if (! is_array($jobs) || ! array_is_list($jobs) || array_diff($jobs, $known)) {
            throw new OperationException('invalid', 'Jobs are a list of: '.implode(', ', $known).'.');
        }

        return array_values(array_unique($jobs));
    }

    /**
     * Harnesses an agent starts without, by key: every agent starts with the core tools, and these switch whole groups of
     * them off, so the agent's resources pane shows only what it works with. Factory, the core, cannot be switched off.
     *
     * @return list<string>
     */
    private static function harnessesOff(mixed $keys): array
    {
        $known = array_values(array_filter(array_map(fn (array $h): ?string => empty($h['core']) ? $h['key'] : null, ToolRegistry::HARNESSES)));
        if (! is_array($keys) || ! array_is_list($keys) || array_diff($keys, $known)) {
            throw new OperationException('invalid', 'Harnesses to switch off are a list of: '.implode(', ', $known).'.');
        }

        return array_values(array_unique($keys));
    }

    private static function list(mixed $list): string
    {
        if (! in_array($list, Agent::LISTS, true)) {
            throw new OperationException('invalid', 'A list is one of: '.implode(', ', Agent::LISTS).'.');
        }

        return (string) $list;
    }

    private static function duty(mixed $duty): string
    {
        if (! in_array($duty, Agent::DUTIES, true)) {
            throw new OperationException('invalid', 'A duty is one of: '.implode(', ', Agent::DUTIES).'.');
        }

        return (string) $duty;
    }

    /**
     * What changed between two bodies, top-level key by key, with members compared by name.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public static function diff(array $before, array $after): array
    {
        $flat = function (array $body): array {
            $members = $body['members'] ?? [];
            unset($body['members']);
            foreach ($members as $i => $m) {
                $body['member:'.($m['name'] ?? $m['preset'] ?? $i)] = $m;
            }

            return $body;
        };
        [$b, $a] = [$flat($before), $flat($after)];
        // Compared with keys in a fixed order: MySQL hands JSON objects back in its own order (L12).
        $same = fn (mixed $x, mixed $y): bool => json_encode(self::canonical($x)) === json_encode(self::canonical($y));
        $keys = array_values(array_filter(array_unique([...array_keys($b), ...array_keys($a)]), fn (string $k): bool => ! $same($b[$k] ?? null, $a[$k] ?? null)));

        return ['before' => array_intersect_key($b, array_flip($keys)), 'after' => array_intersect_key($a, array_flip($keys))];
    }

    /** A value with every object's keys sorted, so two that differ only in key order compare equal. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        array_is_list($value) || ksort($value);

        return $value;
    }
}
