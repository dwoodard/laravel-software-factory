<?php

namespace App\Http\Controllers\Factories;

use App\FactoryJobs\JobCatalog;
use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Where a factory is in its life, decided by its project's owner: marking an empty factory live, retiring one, restoring
 * it. And running one of an agent's code-only jobs now.
 */
class LifecycleController extends Controller
{
    public function live(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);

        return $this->act(fn () => FactoryOperations::for($factory)->goLive(Actor::human($request->user()), $this->reason($request)));
    }

    public function retire(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);

        return $this->act(fn () => FactoryOperations::for($factory)->retire(Actor::human($request->user()), $this->reason($request)));
    }

    public function restore(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);

        return $this->act(fn () => FactoryOperations::for($factory)->restore(Actor::human($request->user()), $this->reason($request)));
    }

    public function runJob(Request $request, FactoryInstance $factory, string $key): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $handle = $request->validate(['agent' => ['required', 'string', 'max:64']])['agent'];

        return $this->act(fn () => JobCatalog::run($factory, FactoryOperations::for($factory)->teamFind($handle), $key, Actor::human($request->user())));
    }

    private function reason(Request $request): ?string
    {
        return $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
    }

    private function act(Closure $operation): RedirectResponse
    {
        try {
            $operation();
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['factory' => $e->getMessage()]);
        }

        return back();
    }
}
