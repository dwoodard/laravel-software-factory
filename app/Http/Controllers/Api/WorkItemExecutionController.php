<?php

namespace App\Http\Controllers\Api;

use App\Actions\StartWorkItemRun;
use App\Http\Controllers\Controller;
use App\Http\Resources\WorkflowRunResource;
use App\Models\WorkItem;
use App\Operations\OperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Starts one AI step for a work item. Returns 202 immediately, the job does the work. */
class WorkItemExecutionController extends Controller
{
    public function __invoke(Request $request, WorkItem $workItem, StartWorkItemRun $action): JsonResponse
    {
        Gate::authorize('view', $workItem);
        $data = $request->validate(['agent_id' => ['nullable', 'integer']]);

        try {
            $run = $action->handle($workItem, $request->user(), $data['agent_id'] ?? null);
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (! $run) {
            return response()->json(['message' => 'The factory has no matching agent.'], 422);
        }

        return (new WorkflowRunResource($run->load(['agent', 'workItem'])))->response()->setStatusCode(202);
    }
}
