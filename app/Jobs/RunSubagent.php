<?php

namespace App\Jobs;

use App\Models\SubagentRun;
use App\Services\Activity;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one subagent. It has its own queue, so a subagent never waits behind a parent turn and a parent turn
 * never holds the worker a subagent needs. The run row is the state: this job claims it, and every outcome is a
 * conditional update on `running`, so a cancelled or recovered run is never overwritten.
 */
class RunSubagent implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'subagents';

    public int $tries = 1;

    // Set in the constructor to the run's own time limit plus 30 seconds, so the job is killed shortly after the deadline even
    // if the model call never returns. Horizon's supervisor timeout (config/horizon.php) must be at least the configured
    // ceiling plus 30, and so must the queue connection's retry_after: Redis has 960, the database connection only 90, so on
    // it a run longer than 90 seconds is treated as lost and failed. Horizon needs Redis anyway.
    public int $timeout = 330;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId)
    {
        $this->onQueue(self::QUEUE);
        $this->afterCommit();
        $this->timeout = (int) (SubagentRun::query()->whereKey($runId)->value('timeout_seconds') ?? config('factory.subagents.timeout_seconds')) + 30;
    }

    /** @return list<string> */
    public function tags(): array
    {
        $run = SubagentRun::query()->find($this->runId);

        return array_values(array_filter(['subagent-run:'.$this->runId, $run ? 'factory:'.$run->factory_id : null, $run?->parent_agent_id ? 'parent-agent:'.$run->parent_agent_id : null]));
    }

    public function handle(): void
    {
        $pending = SubagentRun::query()->whereKey($this->runId)->where('status', 'pending')->first();
        if (! $pending) {
            return;
        }

        // Start and deadline are set in the same update, so a worker that dies right after claiming leaves a deadline for Recovery to act on.
        $claimed = SubagentRun::query()->whereKey($this->runId)->where('status', 'pending')->update([
            'status' => 'running', 'started_at' => now(), 'deadline_at' => now()->addSeconds($pending->timeout_seconds), 'updated_at' => now(),
        ]);
        if ($claimed !== 1) {
            return;
        }

        $run = SubagentRun::query()->findOrFail($this->runId);

        try {
            $runtime = app(LaravelAiRuntime::class);
            $text = trim($runtime->runSubagent($run->refresh()));

            $limit = $run->fresh()->limit;
            $this->settle($limit ? 'limit_reached' : 'completed', [
                'output' => $text !== '' ? $text : ($limit ? "Stopped at the {$limit} limit before giving an answer." : ''),
                'partial' => $limit !== null,
            ]);
        } catch (Throwable $e) {
            $this->settle('failed', ['error' => $e->getMessage()]);
        }
    }

    /** Called by the queue when the job dies without handle() finishing, for example when it times out. */
    public function failed(Throwable $e): void
    {
        $this->settle('failed', ['error' => $e->getMessage()]);
    }

    /** @param array<string, mixed> $values */
    private function settle(string $status, array $values): void
    {
        $settled = SubagentRun::query()->whereKey($this->runId)->where('status', 'running')
            ->update($values + ['status' => $status, 'finished_at' => now(), 'updated_at' => now()]);

        if ($settled === 1) {
            self::announce(SubagentRun::query()->findOrFail($this->runId));
        }
    }

    /** Record the outcome and, if a conversation is waiting for it, hand the result back to that conversation. */
    public static function announce(SubagentRun $run): void
    {
        Activity::record($run->factoryInstance, 'subagent.'.$run->status, "Subagent {$run->id} {$run->status}".($run->limit ? " ({$run->limit} limit)" : '').($run->error ? ': '.$run->error : ''), null, "subagent:{$run->id}");

        if ($run->conversation_id && $run->user_id) {
            ResumeConversation::dispatch($run->conversation_id, $run->user_id, $run->id);
        }
    }
}
