<?php

namespace App\Actions;

use App\Jobs\ExecuteWorkflowRun;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Pipeline\CodeChangeJob;
use App\Services\Activity;

/**
 * Start a work item and queue it. A work item with an approved spec runs the code-change pipeline, with the factory's
 * agents by duty; any other runs one AI step on an agent (the lead unless one is named). Returns null when the factory
 * has no matching agent, and throws when a ready item's factory lacks the team a pipeline needs or it is already running.
 */
class StartWorkItemRun
{
    public function handle(WorkItem $workItem, ?User $user, ?int $agentId = null): ?WorkflowRun
    {
        // An empty factory waits for a person to mark it live, and a retired one runs nothing.
        if ($why = $workItem->factoryInstance->runBlocker()) {
            throw new OperationException('invalid', $why);
        }
        if ($workItem->spec_status === 'ready') {
            return $this->pipeline($workItem, $user);
        }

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

    private function pipeline(WorkItem $workItem, ?User $user): WorkflowRun
    {
        $team = FactoryOperations::for($workItem->factoryInstance)->pipelineTeam();
        if ($workItem->runs()->whereIn('status', ['pending', 'running', 'waiting'])->exists()) {
            throw new OperationException('invalid', 'This work item is already running.');
        }

        // The steps are made as the job reaches them, so the run's record is what actually happened.
        $run = $workItem->runs()->create(['agent_id' => $team['developer']->id, 'status' => 'pending', 'requested_by_user_id' => $user?->id, 'definition' => ['job' => CodeChangeJob::KEY]]);

        ExecuteWorkflowRun::dispatch($run->id);
        Activity::record($workItem->factoryInstance, 'run.started', "Run {$run->id} started the code-change pipeline for \"{$workItem->title}\"", $user, "work-item:{$workItem->id}");

        return $run->refresh();
    }
}
