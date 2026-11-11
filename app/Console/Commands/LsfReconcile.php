<?php

namespace App\Console\Commands;

use App\Jobs\ExecuteWorkflowRun;
use App\Models\Conversation;
use App\Models\WorkflowRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('lsf:reconcile')]
#[Description('Fail interrupted runs and conversation turns, and re-queue runs that were never picked up')]
class LsfReconcile extends Command
{
    public function handle(): int
    {
        $stale = now()->subSeconds(config('lsf.stale_after_seconds'));
        $requeue = now()->subSeconds(config('lsf.requeue_pending_after_seconds'));
        $message = 'Interrupted: the worker stopped before this finished.';

        $interrupted = WorkflowRun::query()->with(['steps', 'workItem'])
            ->where('status', 'running')->where('started_at', '<', $stale)->get();

        foreach ($interrupted as $run) {
            $run->steps()->where('status', 'running')->update(['status' => 'failed', 'error' => $message]);
            $run->update(['status' => 'failed', 'finished_at' => now()]);
            $run->workItem->update(['status' => 'failed']);
        }

        $lost = WorkflowRun::query()->where('status', 'pending')->where('created_at', '<', $requeue)->get();
        $lost->each(fn (WorkflowRun $run) => ExecuteWorkflowRun::dispatch($run->id));

        $turns = Conversation::query()->where('turn_status', 'thinking')->where('updated_at', '<', $stale)
            ->update(['turn_status' => 'failed', 'pending_input' => null, 'turn_error' => $message]);

        $this->info("Failed {$interrupted->count()} run(s) and {$turns} conversation turn(s); re-queued {$lost->count()} run(s).");

        return self::SUCCESS;
    }
}
