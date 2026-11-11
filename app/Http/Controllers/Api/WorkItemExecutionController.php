<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\WorkflowRunResource;
use App\Jobs\ExecuteWorkflowRun;
use App\Models\WorkItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Starts one AI step for a work item. Returns 202 immediately, the job does the work. */
class WorkItemExecutionController extends Controller
{
    public function __invoke(Request $request, WorkItem $workItem): JsonResponse
    {
        Gate::authorize('view', $workItem);
        $data = $request->validate(['agent_id' => ['nullable', 'integer']]);

        $agent = isset($data['agent_id'])
            ? $workItem->factoryInstance->agents()->whereKey($data['agent_id'])->first()
            : $workItem->factoryInstance->agents()->orderBy('id')->first();

        if (! $agent) {
            return response()->json(['message' => 'The factory has no matching agent.'], 422);
        }

        $run = $workItem->runs()->create(['agent_id' => $agent->id, 'status' => 'pending', 'requested_by_user_id' => $request->user()->id]);
        $run->steps()->create([
            'step_key' => 'ai',
            'type' => 'ai',
            'input' => ['prompt' => trim($workItem->title."\n\n".$workItem->description)],
        ]);

        ExecuteWorkflowRun::dispatch($run->id);

        return (new WorkflowRunResource($run->refresh()))->response()->setStatusCode(202);
    }
}
