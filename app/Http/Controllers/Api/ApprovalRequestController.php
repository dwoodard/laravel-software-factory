<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApprovalRequestResource;
use App\Models\ApprovalRequest;
use App\Models\StepRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApprovalRequestController extends Controller
{
    public function index(StepRun $step_run): JsonResource
    {
        return ApprovalRequestResource::collection($step_run->approvalRequests()->paginate());
    }

    public function store(Request $request, StepRun $step_run): JsonResponse
    {
        $data = $request->validate($this->rules());

        return (new ApprovalRequestResource($step_run->approvalRequests()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(ApprovalRequest $approvalRequest): JsonResource
    {
        return new ApprovalRequestResource($approvalRequest);
    }

    public function update(Request $request, ApprovalRequest $approvalRequest): JsonResource
    {
        $data = $request->validate($this->rules($approvalRequest));
        $approvalRequest->update($data);

        return new ApprovalRequestResource($approvalRequest);
    }

    public function destroy(ApprovalRequest $approvalRequest): JsonResponse
    {
        $approvalRequest->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?ApprovalRequest $current = null): array
    {
        $rules = [
            'requested_action' => 'required|array',
            'status' => 'sometimes|in:pending,approved,rejected',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
