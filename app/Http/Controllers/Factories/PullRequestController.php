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
use Inertia\Inertia;

/** A person opens a draft GitHub pull request from a member's worktree branch. Only the project's owner may (D1). */
class PullRequestController extends Controller
{
    public function store(Request $request, FactoryInstance $factory, Agent $agent): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            $pr = FactoryOperations::for($factory)->pullRequestOpen(Actor::human($request->user()), $agent);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['pull_request' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Opened pull request #{$pr['number']} as a draft."]);

        return back();
    }
}
