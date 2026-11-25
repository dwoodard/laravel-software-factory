<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\WorkItemResource;
use App\Models\FactoryInstance;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class WorkItemController extends Controller
{
    public function index(FactoryInstance $factory): JsonResource
    {
        Gate::authorize('view', $factory);

        return WorkItemResource::collection($factory->workItems()->paginate());
    }

    public function store(Request $request, FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);
        $request->validate(['title' => 'required|string|max:255', 'description' => 'nullable|string']);
        // The CLI is what calls the API. The item is made through the operations layer, so it is recorded.
        $item = FactoryOperations::for($factory)->workItemCreate(Actor::human($request->user()), [
            'title' => $request->string('title')->toString(), 'description' => $request->filled('description') ? $request->string('description')->toString() : null, 'source' => 'cli',
        ]);

        return (new WorkItemResource($item->refresh()))->response()->setStatusCode(201);
    }

    public function show(WorkItem $workItem): JsonResource
    {
        Gate::authorize('view', $workItem);

        return new WorkItemResource($workItem);
    }

    public function update(Request $request, WorkItem $workItem): JsonResource
    {
        Gate::authorize('update', $workItem);
        $data = $request->validate($this->rules($workItem));
        $workItem->update($data);

        return new WorkItemResource($workItem);
    }

    public function destroy(WorkItem $workItem): JsonResponse
    {
        Gate::authorize('delete', $workItem);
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
