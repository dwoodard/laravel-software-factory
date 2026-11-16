<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\StepRunResource;
use App\Http\Resources\WorkflowRunResource;
use App\Models\FactoryEvent;
use App\Models\StepRun;
use App\Models\WorkflowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** One run with its steps, the agent that ran it, and the factory's activity for its work item. */
class WorkflowRunResultController extends Controller
{
    public function __invoke(WorkflowRun $workflowRun): JsonResponse
    {
        Gate::authorize('view', $workflowRun);
        $workflowRun->load(['workItem.factoryInstance', 'agent', 'steps']);
        $item = $workflowRun->workItem;

        $history = FactoryEvent::query()->where('factory_id', $item->factory_id)->where('subject', "work-item:{$item->id}")
            ->orderBy('id')->get()->map(fn (FactoryEvent $e) => ['at' => $e->getAttribute('created_at')?->toIso8601String(), 'kind' => $e->kind, 'summary' => $e->summary]);

        return response()->json([
            'run' => (new WorkflowRunResource($workflowRun))->resolve(),
            'work_item' => ['id' => $item->id, 'title' => $item->title, 'description' => $item->description, 'status' => $item->status],
            'factory' => ['name' => $item->factoryInstance->name, 'uuid' => $item->factoryInstance->uuid],
            'steps' => $workflowRun->steps->map(fn (StepRun $step) => (new StepRunResource($step))->resolve() + [
                'tool_calls' => $step->toolCalls()->orderBy('id')->limit(100)->get(['tool', 'status', 'input', 'output', 'error', 'duration_ms'])->toArray(),
            ])->all(),
            'history' => $history,
        ]);
    }
}
