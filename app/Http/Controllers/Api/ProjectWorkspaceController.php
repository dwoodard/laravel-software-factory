<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Operations\OperationException;
use App\Workspaces\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Prepare or refresh the read-only checkout factory tools read from. Owners may only clone the repository URL the
 * project was registered with. Only an administrator may name any other source, including a path on this machine,
 * because cloning a path would let a user read other repositories on the server.
 */
class ProjectWorkspaceController extends Controller
{
    private const REMOTE = '#^(https://|ssh://|git@[\w.\-]+:)#i';

    public function __invoke(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('update', $project);
        $data = $request->validate(['source' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $source = $data['source'] ?? $project->workspaceSource();

        if (! $source) {
            return response()->json(['message' => 'This project has no repository URL. Register one, or an administrator can pass --source or --here.'], 422);
        }

        if (! $request->user()->isFactoryAdmin() && ($source !== $project->repository_url || ! preg_match(self::REMOTE, $source))) {
            return response()->json(['message' => 'Owners can prepare the workspace only from the project\'s registered remote repository (https, ssh or git@). An administrator can use any source.'], 403);
        }

        try {
            $workspace = Workspace::for($project);
            ! isset($data['source']) && $project->followsFolder() && $workspace->follow($source);
            $commit = $workspace->sync($source);
        } catch (OperationException $e) {
            return response()->json(['message' => Str::limit($e->getMessage(), 300)], 422);
        }

        return response()->json(['commit' => $commit, 'project' => $project->name]);
    }

    /** Remove the copy of the code. The project and its factories stay. Prepare it again any time with the POST above. */
    public function destroy(Project $project): JsonResponse
    {
        Gate::authorize('update', $project);

        return response()->json(['deleted' => Workspace::for($project)->destroy(), 'project' => $project->name]);
    }
}
