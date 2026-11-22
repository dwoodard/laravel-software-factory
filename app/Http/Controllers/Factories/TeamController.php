<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** A person adds a member to a factory's team. Owners only. The lead does the same through its add_team_member tool. */
class TeamController extends Controller
{
    public function store(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:60'], 'lane' => ['nullable', 'string', 'max:500'], 'preset' => ['nullable', 'string', 'max:64']]);

        try {
            $member = FactoryOperations::for($factory)->teamAdd(Actor::human($request->user()), $data);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['team' => $e->getMessage()]);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid, 'm' => $member->handle]);
    }

    /** An owner takes a member off the team. Its conversations are kept and show with the lead. */
    public function destroy(Request $request, FactoryInstance $factory, Agent $agent): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            FactoryOperations::for($factory)->teamRemove(Actor::human($request->user()), $agent);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['team' => $e->getMessage()]);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid, 'm' => Agent::LEAD]);
    }
}
