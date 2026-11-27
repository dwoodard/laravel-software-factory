<?php

namespace App\Jobs;

use App\Models\CronJob;
use App\Models\CronRun;
use App\Models\StepRun;
use App\Models\WorkflowRun;
use App\Operations\FactoryOperations;
use App\Pipeline\CodeChangeJob;
use App\Services\Activity;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Workspaces\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs the steps of a workflow run in order. Every state change is written to the
 * database first, so a crash leaves an accurate record of how far the run got.
 */
class ExecuteWorkflowRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public int $workflowRunId)
    {
        $this->timeout = (int) config('factory.run_timeout_seconds');
    }

    public function handle(AgentRuntimeRegistry $runtimes): void
    {
        // Claim the run atomically so a re-queued duplicate does nothing.
        $claimed = WorkflowRun::query()->whereKey($this->workflowRunId)->where('status', 'pending')
            ->update(['status' => 'running', 'started_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $run = WorkflowRun::query()->with(['agent', 'workItem', 'steps'])->findOrFail($this->workflowRunId);
        $run->workItem->update(['status' => 'running']);

        // A code-change run goes one step per job from here.
        if (data_get($run->definition, 'job') === CodeChangeJob::KEY) {
            ContinuePipelineRun::dispatch($run->id);

            return;
        }

        // The agent reads a copy of the project's code, so a run starts by making sure that copy is not days behind.
        Workspace::refresh($run->workItem->factoryInstance->project);

        try {
            foreach ($run->steps->where('status', 'pending') as $step) {
                $this->runStep($run, $step, $runtimes);
            }

            $run->update(['status' => 'completed', 'finished_at' => now()]);
            $run->workItem->update(['status' => 'completed']);
            Activity::record($run->workItem->factoryInstance, 'run.completed', "Run {$run->id} completed", null, "work-item:{$run->work_item_id}");
            $this->reportJob($run);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->workItem->update(['status' => 'failed']);
            Activity::record($run->workItem->factoryInstance, 'run.failed', "Run {$run->id} failed: ".$e->getMessage(), null, "work-item:{$run->work_item_id}");
        }
    }

    /** A run a scheduled job fired is told in its agent's conversation for the job, so the person reads it where they talk to the agent. */
    private function reportJob(WorkflowRun $run): void
    {
        $jobId = CronRun::query()->where('work_item_id', $run->work_item_id)->value('cron_job_id');
        $job = $jobId ? CronJob::query()->whereKey($jobId)->first() : null;
        $step = $run->steps()->where('step_key', 'ai')->first();
        if (! $job || ! $run->agent || ! $step) {
            return;
        }
        try {
            FactoryOperations::for($run->workItem->factoryInstance)->jobReport($job, $run->agent, (string) ($run->workItem->description ?: data_get($step->input, 'prompt', '')), (string) data_get($step->output, 'text', ''));
        } catch (Throwable) {
            // The run is done and recorded; a report that cannot be written must not fail it.
        }
    }

    private function runStep(WorkflowRun $run, StepRun $step, AgentRuntimeRegistry $runtimes): void
    {
        $step->update(['status' => 'running', 'attempts' => $step->attempts + 1]);

        try {
            $agent = $run->agent ?? throw new \RuntimeException('The workflow run has no agent.');
            // What the step ran with, kept on the step so the page can always show it. A CLI with no model picked uses its own default.
            $step->update(['input' => [...(array) $step->input, 'started_at' => now()->toIso8601String(), 'runtime' => $agent->runtime, 'model' => $agent->model ?: ($agent->runtime === 'laravel-ai' ? config('factory.default_model') : null)]]);
            $text = $runtimes->for($agent->runtime)->run($agent, (string) data_get($step->input, 'prompt', ''), $step);

            $step->update(['status' => 'completed', 'output' => ['text' => $text], 'error' => null]);
        } catch (Throwable $e) {
            $step->update(['status' => 'failed', 'error' => $e->getMessage()]);

            throw $e;
        }
    }
}
