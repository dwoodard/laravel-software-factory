<?php

namespace App\Pipeline;

use App\Models\Decision;
use App\Models\StepRun;
use App\Models\WorkflowRun;
use App\Operations\FactoryOperations;
use App\Services\Activity;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\Cost;
use App\Services\ModelCatalog;
use App\Services\Notifier;
use App\Workspaces\WorkingCopy;
use RuntimeException;

/**
 * Runs a code-change job step by step. Each step is written to the database before it starts and when it ends, under a
 * key unique in its run, so a run that a stopped worker left behind resumes at its first step that did not complete.
 */
final class PipelineRunner
{
    /** A guard against a job that never ends: more steps than any run of max_rounds can take. */
    private const MAX_STEPS = 40;

    public function __construct(private AgentRuntimeRegistry $runtimes, private CodeChangeJob $job) {}

    /** Run every step to the end, in this process. The queue runs one step per job instead (ContinuePipelineRun). */
    public function run(WorkflowRun $run): string
    {
        for ($i = 0; $i < self::MAX_STEPS; $i++) {
            if (($outcome = $this->advance($run)) !== null) {
                return $outcome;
            }
        }

        throw new RuntimeException('The run took more steps than any run should, so it was stopped.');
    }

    /**
     * Run the next step. Returns how the run ended once it has, or null when there is more to do. A run over its time
     * limit goes straight to package, so a person sees what it has, and the limit it hit is recorded on the run.
     */
    public function advance(WorkflowRun $run): ?string
    {
        if ($run->steps()->count() >= self::MAX_STEPS) {
            throw new RuntimeException('The run took more steps than any run should, so it was stopped.');
        }

        $next = $this->job->next($run);
        if (isset($next['done'])) {
            return $next['done'];
        }

        if ($next['name'] !== 'package' && ($limit = $this->limitHit($run)) !== null) {
            if ($run->base_commit === null) {
                throw new RuntimeException("The run hit its {$limit} limit before its copy was ready.");
            }
            $run->update(['definition' => [...(array) $run->definition, 'limit' => $limit]]);
            Activity::record($run->workItem->factoryInstance, 'pipeline.limit', "Run {$run->id} hit its {$limit} limit, so it is packaged as it is", null, "work-item:{$run->work_item_id}");
            Notifier::notify($run->workItem->factoryInstance, 'limit', "Run {$run->id} of \"{$run->workItem->title}\" stopped at its {$limit} limit. What it had is packaged for review.", $run->work_item_id);
            $next = ['key' => 'package', 'name' => 'package', 'round' => $next['round'], 'duty' => null];
        }

        $this->step($run, $next);

        return $run->status === 'waiting' ? 'waiting' : null;
    }

    /** Which of the run's limits it is over, if any: its time, then its cost. */
    private function limitHit(WorkflowRun $run): ?string
    {
        $seconds = (int) config('factory.run_timeout_seconds');
        if ($run->started_at && $seconds > 0 && $run->started_at->diffInSeconds(now()) > $seconds) {
            return 'time';
        }
        $dollars = (float) config('factory.pipeline.max_run_cost_usd');

        return $dollars > 0 && self::cost($run) > $dollars ? 'cost' : null;
    }

    /**
     * What a run's agent steps cost so far, in dollars, from the tokens each recorded and factory.prices. A model with no
     * price counts as free here; factory:doctor warns about it.
     */
    public static function cost(WorkflowRun $run): float
    {
        $catalog = app(ModelCatalog::class);
        $total = 0.0;
        foreach ($run->steps()->where('type', 'agent')->get() as $step) {
            $usage = (array) data_get($step->input, 'usage', []);
            $runtime = (string) data_get($step->input, 'runtime', 'laravel-ai');
            $provider = $runtime === 'laravel-ai' ? (string) (data_get($step->input, 'provider') ?: config('factory.default_provider')) : $runtime;
            $price = Cost::price($catalog, $provider, (string) (data_get($step->input, 'model') ?: config('factory.default_model')));
            $price && $total += ((int) ($usage['input_tokens'] ?? 0) * $price[0] + (int) ($usage['output_tokens'] ?? 0) * $price[1]) / 1_000_000;
        }

        return $total;
    }

    /** @param  array{key: string, name: string, round: int, duty: ?string}  $next */
    private function step(WorkflowRun $run, array $next): void
    {
        $agent = $next['duty'] ? (FactoryOperations::for($run->workItem->factoryInstance)->pipelineTeam()[$next['duty']] ?? null) : null;
        // A step that a stopped worker left unfinished is run again in the same row.
        $step = $run->steps()->firstOrCreate(['step_key' => $next['key']], ['type' => $agent ? 'agent' : 'system', 'status' => 'pending']);
        $interrupted = $step->status === 'running';
        $step->update([
            'status' => 'running', 'attempts' => $step->attempts + 1, 'error' => null,
            'input' => array_filter(['duty' => $next['duty'], 'round' => $next['round'], 'started_at' => now()->toIso8601String(),
                'agent' => $agent?->name, 'runtime' => $agent?->runtime, 'provider' => $agent?->provider, 'model' => $agent?->model]),
        ]);
        Activity::record($run->workItem->factoryInstance, 'pipeline.step', "Run {$run->id}: {$next['key']} started".($agent ? " ({$agent->name})" : ''), null, "work-item:{$run->work_item_id}");

        try {
            $output = $agent ? $this->agentStep($run, $step, $next['name'], $interrupted) : $this->job->system($next['name'], $run);
            // A question to the person parks the step and the run; the answer puts them back (FactoryOperations::resumeWaitingRun).
            // A question that carries an assumption does not: the run goes ahead with it and the person corrects it later.
            if ($agent && Decision::query()->where('workflow_run_id', $run->id)->where('status', 'pending')->whereNull('assumed')->exists()) {
                $step->update(['status' => 'waiting', 'output' => $output]);
                $run->update(['status' => 'waiting']);

                return;
            }
            $step->update(['status' => 'completed', 'output' => $output]);
        } catch (\Throwable $e) {
            $step->update(['status' => 'failed', 'error' => $e->getMessage()]);

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function agentStep(WorkflowRun $run, StepRun $step, string $name, bool $interrupted): array
    {
        $agent = FactoryOperations::for($run->workItem->factoryInstance)->pipelineTeam()[CodeChangeJob::AGENT_STEPS[$name]];
        $last = in_array($name, ['implement', 'test'], true) ? $this->job->lastRound($run) : [];
        // A round started because review found problems carries only those; one after a failed verify carries the failures.
        $prompt = PipelinePrompts::for($name, $run, $this->job->plan($run), $last);
        $interrupted && $prompt = "[Note: an earlier attempt at this step was interrupted. Look at the copy as it is now, with show_diff, before you change anything.]\n\n".$prompt;

        $text = $this->runtimes->for($agent->runtime)->run($agent, $prompt, $step->refresh());
        $output = ['text' => $text];

        if ($name === 'implement') {
            $diff = WorkingCopy::forRun($run)->diff($run->base_commit);
            $output += ['files_changed' => count($diff['files']), 'insertions' => $diff['insertions'], 'deletions' => $diff['deletions']];
        }
        if ($name === 'review') {
            $output['must_fix'] = CodeChangeJob::mustFix($text);
        }

        return $output;
    }
}
