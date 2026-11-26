<?php

namespace App\Jobs;

use App\Models\StepRun;
use App\Models\WorkflowRun;
use App\Pipeline\CodeChangeJob;
use App\Pipeline\PipelineRunner;
use App\Services\Activity;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Workspaces\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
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

    public function handle(AgentRuntimeRegistry $runtimes, PipelineRunner $pipeline): void
    {
        // Claim the run atomically so a re-queued duplicate does nothing.
        $claimed = WorkflowRun::query()->whereKey($this->workflowRunId)->where('status', 'pending')
            ->update(['status' => 'running', 'started_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $run = WorkflowRun::query()->with(['agent', 'workItem', 'steps'])->findOrFail($this->workflowRunId);
        $run->workItem->update(['status' => 'running']);

        if (data_get($run->definition, 'job') === CodeChangeJob::KEY) {
            $this->pipeline($run, $pipeline);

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
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->workItem->update(['status' => 'failed']);
            Activity::record($run->workItem->factoryInstance, 'run.failed', "Run {$run->id} failed: ".$e->getMessage(), null, "work-item:{$run->work_item_id}");
        }
    }

    /** A code-change run: the job decides its steps. A run that packaged its change leaves the work item in review. */
    private function pipeline(WorkflowRun $run, PipelineRunner $pipeline): void
    {
        $factory = $run->workItem->factoryInstance;

        try {
            $outcome = $pipeline->run($run);
            $run->update(['status' => $outcome, 'finished_at' => now()]);
            // A packaged run left the item in review; one that changed nothing is finished.
            $outcome === 'no_change' && $run->workItem->update(['status' => 'completed']);
            Activity::record($factory, 'run.'.$outcome, "Run {$run->id} ".str_replace('_', ' ', $outcome), null, "work-item:{$run->work_item_id}");
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->workItem->update(['status' => 'failed']);
            Activity::record($factory, 'run.failed', "Run {$run->id} failed: ".Str::limit($e->getMessage(), 200), null, "work-item:{$run->work_item_id}");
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
