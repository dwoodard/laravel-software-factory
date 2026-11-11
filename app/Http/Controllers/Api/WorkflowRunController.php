<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\WorkflowRunResource;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkflowRunController extends Controller
{
    public function index(WorkItem $work_item): JsonResource
    {
        return WorkflowRunResource::collection($work_item->runs()->paginate());
    }

    public function store(Request $request, WorkItem $work_item): JsonResponse
    {
        $data = $request->validate($this->rules());

        return (new WorkflowRunResource($work_item->runs()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(WorkflowRun $workflowRun): JsonResource
    {
        return new WorkflowRunResource($workflowRun);
    }

    public function update(Request $request, WorkflowRun $workflowRun): JsonResource
    {
        $data = $request->validate($this->rules($workflowRun));
        $workflowRun->update($data);

        return new WorkflowRunResource($workflowRun);
    }

    public function destroy(WorkflowRun $workflowRun): JsonResponse
    {
        $workflowRun->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?WorkflowRun $current = null): array
    {
        $rules = [
            'status' => 'sometimes|in:'.implode(',', array_column(RunStatus::cases(), 'value')).'',
            'definition' => 'nullable|array',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
