<?php

namespace App\Actions;

use App\Jobs\ExecuteWorkflowRun;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Services\Activity;

/** Create a run with one AI step for a work item and queue it. Returns null when the factory has no matching agent. */
class StartWorkItemRun
{
    public function handle(WorkItem $workItem, ?User $user, ?int $agentId = null): ?WorkflowRun
    {
        $agents = $workItem->factoryInstance->agents();
        $agent = $agentId ? $agents->whereKey($agentId)->first() : $workItem->factoryInstance->lead();

        if (! $agent) {
            return null;
        }

        $run = $workItem->runs()->create(['agent_id' => $agent->id, 'status' => 'pending', 'requested_by_user_id' => $user?->id]);
        $run->steps()->create([
            'step_key' => 'ai',
            'type' => 'ai',
            'input' => ['prompt' => trim($workItem->title."\n\n".$workItem->description)],
        ]);

        ExecuteWorkflowRun::dispatch($run->id);
        Activity::record($workItem->factoryInstance, 'run.started', "Run {$run->id} started for \"{$workItem->title}\"", $user, "work-item:{$workItem->id}");

        return $run->refresh();
    }
}
