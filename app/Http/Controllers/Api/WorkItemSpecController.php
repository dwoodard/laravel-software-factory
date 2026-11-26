<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Tools\Platform\WorkItems\GetWorkItem;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A work item's spec through the API, for the CLI. Members read it; only the project's owner writes, approves, sends back or reopens it (D1). */
class WorkItemSpecController extends Controller
{
    public function show(WorkItem $workItem): JsonResponse
    {
        Gate::authorize('view', $workItem);

        return response()->json(['data' => GetWorkItem::present($workItem)]);
    }

    public function update(Request $request, WorkItem $workItem): JsonResponse
    {
        Gate::authorize('update', $workItem);
        $request->validate(['goal' => 'required|string|max:1000', 'scope' => 'nullable|array', 'criteria' => 'required|array|min:1|max:10', 'reason' => 'nullable|string|max:500']);

        return $this->act(fn (FactoryOperations $ops) => $ops->specDraft(Actor::human($request->user()), $workItem, $request->only(['goal', 'scope', 'criteria']), $request->input('reason')), $workItem);
    }

    public function sendBack(Request $request, WorkItem $workItem): JsonResponse
    {
        Gate::authorize('update', $workItem);
        $request->validate(['note' => 'required|string|max:2000']);

        return $this->act(fn (FactoryOperations $ops) => $ops->specSendBack(Actor::human($request->user()), $workItem, (string) $request->input('note')), $workItem);
    }

    public function approve(Request $request, WorkItem $workItem): JsonResponse
    {
        Gate::authorize('update', $workItem);

        return $this->act(fn (FactoryOperations $ops) => $ops->specApprove(Actor::human($request->user()), $workItem), $workItem);
    }

    public function reopen(Request $request, WorkItem $workItem): JsonResponse
    {
        Gate::authorize('update', $workItem);

        return $this->act(fn (FactoryOperations $ops) => $ops->specReopen(Actor::human($request->user()), $workItem), $workItem);
    }

    /** @param  Closure(FactoryOperations): WorkItem  $operation */
    private function act(Closure $operation, WorkItem $workItem): JsonResponse
    {
        try {
            $item = $operation(FactoryOperations::for($workItem->factoryInstance));
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['spec' => [$e->getMessage()]]], 422);
        }

        return response()->json(['data' => GetWorkItem::present($item->refresh())]);
    }
}
