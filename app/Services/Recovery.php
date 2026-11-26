<?php

namespace App\Services;

use App\Jobs\ContinuePipelineRun;
use App\Jobs\ExecuteWorkflowRun;
use App\Jobs\RunSubagent;
use App\Models\Conversation;
use App\Models\StepRun;
use App\Models\SubagentRun;
use App\Models\ToolCall;
use App\Models\WorkflowRun;
use App\Operations\TeamRooms;
use App\Pipeline\CodeChangeJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Models\ConversationMessage;

/**
 * Reconciles work that a crashed or stopped worker left behind.
 *
 * Rules:
 * - Every change is a conditional update on the state we saw, so concurrent or repeated recovery
 *   changes a row at most once.
 * - Pending work never started, so it is safe to queue again (the job claims it atomically).
 * - Running work may have partly happened, so it is never re-run. It is finished if the record shows
 *   it was done, otherwise failed with a message appended to any earlier diagnostic.
 */
class Recovery
{
    public const MESSAGE = 'Interrupted: the worker stopped before this finished.';

    /** @return array{completed: int, failed: int, requeued: int, resumed: int, turns_recovered: int, turns_failed: int, subagents_failed: int, tool_calls_failed: int} */
    public function run(): array
    {
        $result = ['completed' => 0, 'failed' => 0, 'requeued' => 0, 'resumed' => 0, 'turns_recovered' => 0, 'turns_failed' => 0, 'subagents_failed' => 0, 'tool_calls_failed' => 0];

        // A code-change run is judged by its latest step, not its start: a long run is fine as long as its steps move.
        foreach (WorkflowRun::query()->where('status', 'running')->where('definition', 'like', '%'.CodeChangeJob::KEY.'%')->get() as $run) {
            match ($this->resumePipeline($run)) {
                'resumed' => $result['resumed']++,
                'failed' => $result['failed']++,
                default => null,
            };
        }

        $staleRuns = WorkflowRun::query()->where('status', 'running')->where(fn ($q) => $q->whereNull('definition')->orWhere('definition', 'not like', '%'.CodeChangeJob::KEY.'%'))
            ->where('started_at', '<', now()->subSeconds(config('factory.stale_after_seconds')))->pluck('id');

        foreach ($staleRuns as $id) {
            match ($this->settleRun($id)) {
                'completed' => $result['completed']++,
                'failed' => $result['failed']++,
                default => null,
            };
        }

        $lost = WorkflowRun::query()->where('status', 'pending')
            ->where('created_at', '<', now()->subSeconds(config('factory.requeue_pending_after_seconds')))->pluck('id');
        $lost->each(fn (int $id) => ExecuteWorkflowRun::dispatch($id));
        $result['requeued'] = $lost->count();

        $staleTurns = Conversation::query()->whereIn('turn_status', ['thinking', 'stopping'])
            ->where('updated_at', '<', now()->subSeconds(config('factory.stale_after_seconds')))->pluck('id');

        foreach ($staleTurns as $id) {
            match ($this->settleTurn($id)) {
                'recovered' => $result['turns_recovered']++,
                'failed' => $result['turns_failed']++,
                default => null,
            };
        }

        $result['subagents_failed'] = $this->settleSubagents();
        $result['tool_calls_failed'] = $this->settleToolCalls();

        return $result;
    }

    /**
     * A subagent run is never re-run, because a retry could repeat a tool that already changed something. One that is
     * still running well past its own deadline, or one that waited in the queue longer than a stale turn would, is failed and reported to its parent.
     */
    public function settleSubagents(): int
    {
        $grace = 60;
        $stuck = SubagentRun::query()->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('status', 'running')->where('deadline_at', '<', now()->subSeconds($grace)))
            ->orWhere(fn ($q) => $q->where('status', 'pending')->where('created_at', '<', now()->subSeconds(config('factory.stale_after_seconds')))))
            ->get();

        $failed = 0;
        foreach ($stuck as $run) {
            $claimed = SubagentRun::query()->whereKey($run->id)->where('status', $run->status)
                ->update(['status' => 'failed', 'error' => self::MESSAGE, 'finished_at' => now(), 'updated_at' => now()]);
            if ($claimed === 1) {
                $failed++;
                RunSubagent::announce($run->fresh());
            }
        }

        return $failed;
    }

    /**
     * A tool call still running long after it began belongs to a worker that stopped. It is never run again, because it
     * may have changed something before it stopped. It is marked failed so a person can see it and decide.
     */
    public function settleToolCalls(): int
    {
        $stuck = ToolCall::query()->where('status', 'running')
            ->where('created_at', '<', now()->subSeconds(config('factory.stale_after_seconds')))->get();

        $failed = 0;
        foreach ($stuck as $call) {
            $claimed = ToolCall::query()->whereKey($call->id)->where('status', 'running')->update(['status' => 'failed', 'error' => self::MESSAGE]);
            if ($claimed === 1) {
                $failed++;
                Activity::record($call->factoryInstance, 'tool.interrupted', "Tool call {$call->id} ({$call->tool}) was interrupted", null, $call->conversation_id ? "conversation:{$call->conversation_id}" : null);
            }
        }

        return $failed;
    }

    /**
     * A code-change run whose steps stopped moving is carried on from its unfinished step, by a new job. A step that has
     * already been tried three times fails the run instead, so a step that always kills its worker does not loop.
     *
     * @return 'resumed'|'failed'|null null when the run is still moving
     */
    public function resumePipeline(WorkflowRun $run): ?string
    {
        $latest = $run->steps()->max('updated_at');
        $moved = $latest ? Carbon::parse($latest) : $run->started_at;
        if ($moved && $moved->gt(now()->subSeconds(config('factory.stale_after_seconds')))) {
            return null;
        }

        $stuck = $run->steps()->where('status', 'running')->first();
        if ($stuck && $stuck->attempts >= 3) {
            StepRun::query()->whereKey($stuck->id)->update(['status' => 'failed', 'error' => self::MESSAGE.' It was tried three times.']);
            $claimed = WorkflowRun::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'failed', 'finished_at' => now()]);
            $claimed === 1 && $run->workItem()->update(['status' => 'failed']);

            return $claimed === 1 ? 'failed' : null;
        }

        // Touched first, so the next reconcile does not queue it again while this job waits for a worker.
        $stuck?->touch();
        ContinuePipelineRun::dispatch($run->id);
        Activity::record($run->workItem->factoryInstance, 'run.resumed', "Run {$run->id} stopped moving and was picked up again", null, "work-item:{$run->work_item_id}");

        return 'resumed';
    }

    /** @return 'completed'|'failed'|null null when another process already settled it. */
    public function settleRun(int $id): ?string
    {
        $run = WorkflowRun::query()->with(['steps', 'workItem'])->find($id);

        if (! $run || $run->status !== 'running') {
            return null;
        }

        $finished = $run->steps->isNotEmpty() && $run->steps->every(fn (StepRun $s) => $s->status === 'completed');
        $outcome = $finished ? 'completed' : 'failed';

        $claimed = WorkflowRun::query()->whereKey($id)->where('status', 'running')
            ->update(['status' => $outcome, 'finished_at' => now()]);

        if ($claimed !== 1) {
            return null;
        }

        if (! $finished) {
            foreach ($run->steps->whereIn('status', ['running', 'pending']) as $step) {
                $error = $step->error ? $step->error."\n".self::MESSAGE : self::MESSAGE;
                StepRun::query()->whereKey($step->id)->whereIn('status', ['running', 'pending'])->update(['status' => 'failed', 'error' => $error]);
            }
        }

        $run->workItem()->where('status', 'running')->update(['status' => $outcome]);
        Activity::record($run->workItem->factoryInstance, 'run.recovered', "Run {$id} {$outcome} by recovery", null, "work-item:{$run->work_item_id}");

        return $outcome;
    }

    /** @return 'recovered'|'failed'|null null when another process already settled it. */
    public function settleTurn(string $id): ?string
    {
        $conversation = Conversation::query()->find($id);

        if (! $conversation || ! in_array($conversation->turn_status, ['thinking', 'stopping'], true)) {
            return null;
        }

        // A turn a person stopped has nothing left to wait for.
        if ($conversation->turn_status === 'stopping') {
            return DB::table('factory_conversations')->where('id', $id)->where('turn_status', 'stopping')
                ->update(['turn_status' => 'idle', 'pending_input' => null, 'turn_error' => null, 'updated_at' => now()]) === 1 ? 'recovered' : null;
        }

        // The worker may have died after the reply was stored but before the status was updated.
        $answered = ConversationMessage::query()
            ->where('conversation_id', $id)->where('role', 'assistant')
            ->where('created_at', '>=', $conversation->updated_at)->exists();

        $update = $answered
            ? ['turn_status' => 'idle', 'pending_input' => null, 'turn_error' => null]
            : ['turn_status' => 'failed', 'pending_input' => null, 'turn_error' => self::MESSAGE];

        $claimed = DB::table('factory_conversations')->where('id', $id)->where('turn_status', 'thinking')
            ->where('updated_at', $conversation->updated_at)->update($update + ['updated_at' => now()]);

        // A member's turn that a team conversation was waiting on says so there, so the lead is never left waiting for good.
        if ($claimed === 1 && ! $answered) {
            TeamRooms::for($conversation->factoryInstance)->tellFailure($conversation, self::MESSAGE);
        }

        return $claimed === 1 ? ($answered ? 'recovered' : 'failed') : null;
    }
}
