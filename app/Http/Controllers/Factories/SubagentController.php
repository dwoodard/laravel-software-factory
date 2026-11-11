<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Models\SubagentRun;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SubagentController extends Controller
{
    /** Only an owner can cancel, the same as the other settings. */
    public function cancel(Request $request, FactoryInstance $factory, SubagentRun $subagentRun): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            FactoryOperations::for($factory)->subagentCancel(Actor::human($request->user()), $subagentRun);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['subagent' => $e->getMessage()]);
        }

        return back();
    }
}
