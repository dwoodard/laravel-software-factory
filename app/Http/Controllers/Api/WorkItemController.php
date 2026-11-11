<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\WorkItemResource;
use App\Models\FactoryInstance;
use App\Models\WorkItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkItemController extends Controller
{
    public function index(FactoryInstance $factory): JsonResource
    {
        return WorkItemResource::collection($factory->workItems()->paginate());
    }

    public function store(Request $request, FactoryInstance $factory): JsonResponse
    {
        $data = $request->validate($this->rules());

        return (new WorkItemResource($factory->workItems()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(WorkItem $workItem): JsonResource
    {
        return new WorkItemResource($workItem);
    }

    public function update(Request $request, WorkItem $workItem): JsonResource
    {
        $data = $request->validate($this->rules($workItem));
        $workItem->update($data);

        return new WorkItemResource($workItem);
    }

    public function destroy(WorkItem $workItem): JsonResponse
    {
        $workItem->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?WorkItem $current = null): array
    {
        $rules = [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'sometimes|in:'.implode(',', array_column(RunStatus::cases(), 'value')).'',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
