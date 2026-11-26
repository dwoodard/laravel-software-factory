<?php

namespace App\Http\Controllers\Factories;

use App\Actions\StartWorkItemRun;
use App\Http\Controllers\Controller;
use App\Models\ChangeSet;
use App\Models\FactoryInstance;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** A person accepts, rejects or sends back a work item's change from the Review view. Only the project's owner may (D1). */
class ChangeSetController extends Controller
{
    public function decide(Request $request, FactoryInstance $factory, WorkItem $workItem): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['decision' => 'required|in:accept,reject', 'reason' => 'nullable|string|max:2000', 'category' => 'nullable|string', 'minutes' => 'nullable|integer']);

        try {
            FactoryOperations::for($factory)->changeSetDecide(Actor::human($request->user()), $this->latest($workItem), $data['decision'] === 'accept', $data['reason'] ?? null, $data['category'] ?? null, isset($data['minutes']) ? (int) $data['minutes'] : null);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['decision' => $e->getMessage()]);
        }

        return back();
    }

    public function retry(Request $request, FactoryInstance $factory, WorkItem $workItem, StartWorkItemRun $start): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['note' => 'required|string|max:2000']);

        try {
            FactoryOperations::for($factory)->changeSetRetry(Actor::human($request->user()), $this->latest($workItem), $data['note']);
            $start->handle($workItem->refresh(), $request->user());
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['note' => $e->getMessage()]);
        }

        return back();
    }

    private function latest(WorkItem $workItem): ChangeSet
    {
        return $workItem->changeSets()->latest('id')->first() ?? throw ValidationException::withMessages(['decision' => 'This work item has no change to decide.']);
    }
}
