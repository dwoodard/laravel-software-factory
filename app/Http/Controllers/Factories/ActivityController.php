<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ActivityController extends Controller
{
    /** Undo a delete or a dismissal from the activity log. The same people who may delete pages may undo. */
    public function undo(Request $request, FactoryInstance $factory, int $event): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $found = $factory->events()->whereKey($event)->firstOrFail();

        try {
            FactoryOperations::for($factory)->undo(Actor::human($request->user()), $found);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['activity' => $e->getMessage()]);
        }

        return back();
    }

    /** Keep what agents did without the person, up to an entry: it leaves the main view. */
    public function keep(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['through' => ['required', 'integer', 'min:1']]);

        try {
            FactoryOperations::for($factory)->doneWithoutYouKeep(Actor::human($request->user()), (int) $data['through']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['activity' => $e->getMessage()]);
        }

        return back();
    }
}
