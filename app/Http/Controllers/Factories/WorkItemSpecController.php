<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** A person edits, approves, sends back or reopens a work item's spec from the work item pane. Only the project's owner may (D1). */
class WorkItemSpecController extends Controller
{
    public function update(Request $request, FactoryInstance $factory, WorkItem $workItem): RedirectResponse
    {
        $request->validate(['goal' => 'required|string|max:1000', 'scope' => 'nullable|array', 'criteria' => 'required|array|min:1|max:10', 'reason' => 'nullable|string|max:500']);

        return $this->act($request, $factory, fn (FactoryOperations $ops, Actor $actor) => $ops->specDraft($actor, $workItem, $request->only(['goal', 'scope', 'criteria']), $request->input('reason')));
    }

    public function sendBack(Request $request, FactoryInstance $factory, WorkItem $workItem): RedirectResponse
    {
        $request->validate(['note' => 'required|string|max:2000']);

        return $this->act($request, $factory, fn (FactoryOperations $ops, Actor $actor) => $ops->specSendBack($actor, $workItem, (string) $request->input('note')));
    }

    public function approve(Request $request, FactoryInstance $factory, WorkItem $workItem): RedirectResponse
    {
        return $this->act($request, $factory, fn (FactoryOperations $ops, Actor $actor) => $ops->specApprove($actor, $workItem));
    }

    public function reopen(Request $request, FactoryInstance $factory, WorkItem $workItem): RedirectResponse
    {
        return $this->act($request, $factory, fn (FactoryOperations $ops, Actor $actor) => $ops->specReopen($actor, $workItem));
    }

    /** @param  Closure(FactoryOperations, Actor): WorkItem  $operation */
    private function act(Request $request, FactoryInstance $factory, Closure $operation): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            $operation(FactoryOperations::for($factory), Actor::human($request->user()));
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['spec' => $e->getMessage()]);
        }

        return back();
    }
}
