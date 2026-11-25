<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApprovalRequestResource;
use App\Models\ApprovalRequest;
use App\Models\StepRun;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ApprovalRequestController extends Controller
{
    public function index(StepRun $step_run): JsonResource
    {
        Gate::authorize('view', $step_run);

        return ApprovalRequestResource::collection($step_run->approvalRequests()->paginate());
    }

    public function store(Request $request, StepRun $step_run): JsonResponse
    {
        Gate::authorize('view', $step_run);
        // A request is always created pending. Only a decision (update) may approve or deny it.
        $data = $request->validate(['requested_action' => 'required|array', 'status' => 'prohibited']);

        return (new ApprovalRequestResource($step_run->approvalRequests()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(ApprovalRequest $approvalRequest): JsonResource
    {
        Gate::authorize('view', $approvalRequest);

        return new ApprovalRequestResource($approvalRequest);
    }

    public function update(Request $request, ApprovalRequest $approvalRequest): JsonResource
    {
        Gate::authorize('update', $approvalRequest);
        $data = $request->validate(['requested_action' => 'sometimes|array', 'status' => 'sometimes|in:approved,denied']);

        if (isset($data['requested_action'])) {
            $approvalRequest->update(['requested_action' => $data['requested_action']]);
        }

        // A decision goes through the operations layer, so it is checked, recorded and told to the agent that asked.
        if (isset($data['status'])) {
            $factory = $approvalRequest->factoryInstance ?? $approvalRequest->stepRun?->workflowRun?->workItem?->factoryInstance;
            abort_if($factory === null, 422, 'This request belongs to no factory.');

            try {
                FactoryOperations::for($factory)->decideApproval(Actor::human($request->user()), $approvalRequest, $data['status'] === 'approved');
            } catch (OperationException $e) {
                throw ValidationException::withMessages(['status' => $e->getMessage()]);
            }
        }

        return new ApprovalRequestResource($approvalRequest->refresh());
    }

    public function destroy(ApprovalRequest $approvalRequest): JsonResponse
    {
        Gate::authorize('delete', $approvalRequest);
        $approvalRequest->delete();

        return response()->json(null, 204);
    }
}
