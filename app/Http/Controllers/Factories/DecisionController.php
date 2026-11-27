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

class DecisionController extends Controller
{
    public function answer(Request $request, FactoryInstance $factory, int $decision): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['answer' => ['required', 'string', 'max:2000']]);
        $found = $factory->decisions()->whereKey($decision)->firstOrFail();

        try {
            FactoryOperations::for($factory)->decisionAnswer(Actor::human($request->user()), $found, $data['answer']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['decision' => $e->getMessage()]);
        }

        return back();
    }

    public function explain(Request $request, FactoryInstance $factory, int $decision): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['about' => ['nullable', 'string', 'max:2000']]);
        $found = $factory->decisions()->whereKey($decision)->firstOrFail();

        try {
            FactoryOperations::for($factory)->decisionExplain(Actor::human($request->user()), $found, $data['about'] ?? null);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['decision' => $e->getMessage()]);
        }

        return back();
    }

    public function dismiss(Request $request, FactoryInstance $factory, int $decision): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $found = $factory->decisions()->whereKey($decision)->firstOrFail();

        try {
            FactoryOperations::for($factory)->decisionDismiss(Actor::human($request->user()), $found);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['decision' => $e->getMessage()]);
        }

        return back();
    }
}
