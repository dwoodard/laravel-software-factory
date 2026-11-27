<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Operations\OperationException;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Worktrees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * One changed file's diff in an agent's worktree, against the person's checkout branch, for a person looking over the work
 * before a pull request. Reading never makes a copy.
 */
class WorktreeDiffController extends Controller
{
    /** A diff longer than this is cut, with a note saying so. */
    private const MAX_CHARS = 60000;

    public function show(Request $request, FactoryInstance $factory, Agent $agent): JsonResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['path' => 'required|string|max:1000']);
        $copy = WorkingCopy::forAgent($agent);
        abort_unless($agent->worksInOwnCopy() && $copy->exists(), 404);

        try {
            $diff = $copy->diff($copy->isWorktree() ? Worktrees::base($factory) : null, self::MAX_CHARS, $data['path']);
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json(['path' => $data['path'], 'diff' => $diff['diff'], 'truncated' => $diff['truncated']]);
    }
}
