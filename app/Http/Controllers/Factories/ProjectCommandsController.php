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

/** A project owner sets the named commands (setup, test) that agents of the project's factories may run without asking each time. */
class ProjectCommandsController extends Controller
{
    public function update(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory->project);
        $data = $request->validate([
            'commands' => ['required', 'array', 'max:'.FactoryOperations::MAX_CHECKS],
            'commands.*' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            FactoryOperations::for($factory)->checksUpdate(Actor::human($request->user()), $data['commands']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['commands' => $e->getMessage()]);
        }

        return back();
    }
}
