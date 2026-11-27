<?php

namespace App\Workspaces;

use App\Models\Agent;
use App\Models\FactoryInstance;
use Illuminate\Support\Facades\Process;

/**
 * The worktrees a factory's agents work in, for a person or the lead to see where each agent's work is and open it. The
 * person's own checkout comes first when the project follows a folder on this machine. Reading never makes a copy.
 */
final class Worktrees
{
    /**
     * @return list<array{kind: 'checkout'|'agent', agent_id: int|null, name: string, handle: string|null, made: bool, branch: string|null, path: string|null, url: string|null, files: int, insertions: int, deletions: int}>
     */
    public static function for(FactoryInstance $factory): array
    {
        $rows = [];
        $project = $factory->project;
        if ($project->followsFolder()) {
            $path = (string) $project->local_path;
            $branch = Process::path($path)->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD']);
            $rows[] = ['kind' => 'checkout', 'agent_id' => null, 'name' => 'Your checkout', 'handle' => null, 'made' => true, 'branch' => $branch->successful() ? trim($branch->output()) : null, 'path' => $path, 'url' => SiteUrls::for($path), 'files' => 0, 'insertions' => 0, 'deletions' => 0];
        }

        foreach ($factory->agents()->orderByRaw('role = ? desc', [Agent::LEAD])->orderBy('id')->get() as $agent) {
            if (! $agent->worksInOwnCopy()) {
                continue;
            }
            $copy = WorkingCopy::forAgent($agent);
            $changes = $copy->changes();
            $rows[] = [
                'kind' => 'agent', 'agent_id' => $agent->id, 'name' => $agent->name, 'handle' => $agent->handle, 'made' => $changes !== null,
                'branch' => $changes !== null ? $copy->currentBranch() : $copy->branch, 'path' => $changes !== null ? $copy->root : null,
                'url' => $changes !== null && $copy->isWorktree() ? SiteUrls::for($copy->root) : null,
                'files' => count($changes['files'] ?? []), 'insertions' => $changes['insertions'] ?? 0, 'deletions' => $changes['deletions'] ?? 0,
            ];
        }

        return $rows;
    }
}
