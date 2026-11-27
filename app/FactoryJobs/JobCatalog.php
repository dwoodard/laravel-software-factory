<?php

namespace App\FactoryJobs;

use App\Contracts\FactoryJob;
use App\Models\Agent;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Support\Str;

/**
 * The prebuilt jobs on this platform, and which agent each belongs to. An agent's jobs are data, set from its blueprint, and
 * show in its Jobs tab. The code-change pipeline is the coding team's job and lives in App\Pipeline.
 */
final class JobCatalog
{
    /** @var list<class-string<FactoryJob>> */
    private const JOBS = [FactorySpinUp::class, GraduationCheck::class, TemplateChange::class, TemplateBackport::class, TemplatesScan::class];

    /** @return array<string, FactoryJob> keyed by job key */
    public static function all(): array
    {
        $jobs = [];
        foreach (self::JOBS as $class) {
            $jobs[$class::key()] = app($class);
        }

        return $jobs;
    }

    public static function find(string $key): ?FactoryJob
    {
        return self::all()[$key] ?? null;
    }

    /** @return list<string> the keys of the jobs an agent has */
    public static function keysFor(Agent $agent): array
    {
        return array_values(array_intersect((array) data_get($agent->settings, 'jobs', []), array_keys(self::all())));
    }

    /**
     * An agent's jobs as its Jobs tab lists them, each with when it last ran.
     *
     * @return list<array<string, mixed>>
     */
    public static function for(Agent $agent): array
    {
        return array_map(function (string $key) use ($agent): array {
            $job = self::all()[$key];
            $last = FactoryEvent::query()->where('factory_id', $agent->factory_id)->where('kind', 'job.ran')->where('subject', "job:{$key}")->latest('id')->first();

            return ['key' => $key, 'name' => $job->name(), 'description' => $job->description(), 'free' => $job->free(), 'suggests' => $job->suggests(), 'tool' => $job->tool(),
                'last' => $last ? ['at' => $last->created_at->toIso8601String(), 'summary' => $last->summary, 'by' => $last->actor] : null];
        }, self::keysFor($agent));
    }

    /**
     * Run one of an agent's code-only jobs now, for a person or the agent itself. The run and what it found are in the
     * activity log under the job.
     *
     * @return array{summary: string, page_id?: int, result?: array<string, mixed>}
     */
    public static function run(FactoryInstance $factory, Agent $agent, string $key, Actor $actor): array
    {
        if ($agent->factory_id !== $factory->id) {
            throw new OperationException('not_found', 'No such agent in this factory.');
        }
        if (! in_array($key, self::keysFor($agent), true)) {
            throw new OperationException('invalid', "{$agent->name} has no job \"{$key}\". Its jobs: ".(implode(', ', self::keysFor($agent)) ?: 'none').'.');
        }
        $job = self::all()[$key];
        if ($job->tool() !== null) {
            throw new OperationException('invalid', "{$job->name()} takes inputs: {$agent->name} runs it with {$job->tool()}.");
        }

        $result = $job->run($factory, $agent, $actor);
        FactoryOperations::for($factory)->record($actor, 'job.ran', Str::limit("{$job->name()}: {$result['summary']}", 250), "job:{$key}", ['agent' => $agent->handle] + (isset($result['page_id']) ? ['page_id' => $result['page_id']] : []));

        return $result;
    }
}
