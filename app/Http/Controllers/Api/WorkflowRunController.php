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
use Illuminate\Support\Facades\Gate;

class WorkflowRunController extends Controller
{
    public function index(WorkItem $work_item): JsonResource
    {
        Gate::authorize('view', $work_item);

        return WorkflowRunResource::collection($work_item->runs()->paginate());
    }

    public function store(Request $request, WorkItem $work_item): JsonResponse
    {
        Gate::authorize('view', $work_item);
        $data = $request->validate($this->rules());

        return (new WorkflowRunResource($work_item->runs()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(WorkflowRun $workflowRun): JsonResource
    {
        Gate::authorize('view', $workflowRun);

        return new WorkflowRunResource($workflowRun);
    }

    public function update(Request $request, WorkflowRun $workflowRun): JsonResource
    {
        Gate::authorize('update', $workflowRun);
        $data = $request->validate($this->rules($workflowRun));
        $workflowRun->update($data);

        return new WorkflowRunResource($workflowRun);
    }

    public function destroy(WorkflowRun $workflowRun): JsonResponse
    {
        Gate::authorize('delete', $workflowRun);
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
