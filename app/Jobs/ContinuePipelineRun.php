<?php

namespace App\Jobs;

use App\Models\WorkflowRun;
use App\Pipeline\PipelineRunner;
use App\Services\Activity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the next step of a code-change run, then queues itself for the step after. One step per job keeps every job
 * inside the worker's timeout however long the whole run takes, and a lock per run means a duplicate does nothing.
 */
class ContinuePipelineRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public int $workflowRunId)
    {
        $this->timeout = (int) config('factory.run_timeout_seconds');
    }

    public function handle(PipelineRunner $pipeline): void
    {
        $lock = Cache::lock("factory.pipeline-run.{$this->workflowRunId}", $this->timeout + 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $run = WorkflowRun::query()->with('workItem')->find($this->workflowRunId);
            if (! $run || $run->status !== 'running') {
                return;
            }
            $outcome = $this->advance($pipeline, $run);
        } finally {
            $lock->release();
        }

        // Queued after the lock is let go, so the next step can take it.
        $outcome === null && self::dispatch($this->workflowRunId);
    }

    /** @return string|null how the run ended, or null when it goes on */
    private function advance(PipelineRunner $pipeline, WorkflowRun $run): ?string
    {
        $factory = $run->workItem->factoryInstance;

        try {
            $outcome = $pipeline->advance($run);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->workItem->update(['status' => 'failed']);
            Activity::record($factory, 'run.failed', "Run {$run->id} failed: ".Str::limit($e->getMessage(), 200), null, "work-item:{$run->work_item_id}");

            return 'failed';
        }

        if ($outcome === 'waiting') {
            Activity::record($factory, 'run.waiting', "Run {$run->id} waits for an answer from the person", null, "work-item:{$run->work_item_id}");

            return $outcome;
        }
        if ($outcome !== null) {
            $run->update(['status' => $outcome, 'finished_at' => now()]);
            // A packaged run left the item in review; one that changed nothing is finished.
            $outcome === 'no_change' && $run->workItem->update(['status' => 'completed']);
            Activity::record($factory, 'run.'.$outcome, "Run {$run->id} ".str_replace('_', ' ', $outcome), null, "work-item:{$run->work_item_id}");
        }

        return $outcome;
    }
}
