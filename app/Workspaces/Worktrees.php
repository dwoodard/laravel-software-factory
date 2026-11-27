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
     * @return list<array{kind: 'checkout'|'agent', agent_id: int|null, name: string, handle: string|null, made: bool, branch: string|null, path: string|null, url: string|null, files: int, changed: list<array{path: string, insertions: int, deletions: int}>, insertions: int, deletions: int, pull_request: array{number: int, url: string}|null, own_commits: int, uncommitted: int, brought: list<array{from: string, commits: int}>}>
     */
    public static function for(FactoryInstance $factory): array
    {
        $rows = [];
        $project = $factory->project;
        $base = null;
        if ($project->followsFolder()) {
            $path = (string) $project->local_path;
            $branch = Process::path($path)->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD']);
            $base = self::base($factory);
            $rows[] = ['kind' => 'checkout', 'agent_id' => null, 'name' => 'Your checkout', 'handle' => null, 'made' => true, 'branch' => $branch->successful() ? trim($branch->output()) : null, 'path' => $path, 'url' => SiteUrls::for($path), 'files' => 0, 'changed' => [], 'insertions' => 0, 'deletions' => 0, 'pull_request' => null, 'own_commits' => 0, 'uncommitted' => 0, 'brought' => []];
        }

        $pulls = collect(PullRequests::for($factory))->keyBy('branch');
        $agents = $factory->agents()->orderByRaw('role = ? desc', [Agent::LEAD])->orderBy('id')->get()->filter(fn (Agent $a): bool => $a->worksInOwnCopy());
        // Whose each commit is: the member whose own worktree made it.
        $madeBy = [];
        foreach ($agents as $agent) {
            foreach (WorkingCopy::forAgent($agent)->commitsMadeHere() as $id) {
                $madeBy[$id] ??= $agent->name;
            }
        }
        foreach ($agents as $agent) {
            $copy = WorkingCopy::forAgent($agent);
            $changes = $copy->changes();
            // A worktree shows everything on its branch that the checkout's branch lacks, committed or not.
            $files = $changes === null ? [] : ($base !== null && $copy->isWorktree() ? $copy->filesSince($base) : $changes['files']);
            // Its commits split into its own and those it brought in from teammates, so a tester holding the developer's work
            // to check it does not look like it wrote that work.
            $commits = $changes !== null && $base !== null ? $copy->commitsSince($base) : [];
            $brought = [];
            $own = 0;
            foreach ($commits as $id) {
                $from = $madeBy[$id] ?? $agent->name;
                $from === $agent->name ? $own++ : $brought[$from] = ($brought[$from] ?? 0) + 1;
            }
            $rows[] = [
                'kind' => 'agent', 'agent_id' => $agent->id, 'name' => $agent->name, 'handle' => $agent->handle, 'made' => $changes !== null,
                'branch' => $changes !== null ? $copy->currentBranch() : $copy->branch, 'path' => $changes !== null ? $copy->root : null,
                'url' => $changes !== null && $copy->isWorktree() ? SiteUrls::for($copy->root) : null,
                'files' => count($files), 'changed' => $files, 'insertions' => array_sum(array_column($files, 'insertions')), 'deletions' => array_sum(array_column($files, 'deletions')),
                'pull_request' => ($pr = $pulls->get((string) ($changes !== null ? $copy->currentBranch() : $copy->branch))) ? ['number' => $pr['number'], 'url' => $pr['url']] : null,
                'own_commits' => $own, 'uncommitted' => count($changes['files'] ?? []),
                'brought' => array_map(fn (string $from, int $n): array => ['from' => $from, 'commits' => $n], array_keys($brought), array_values($brought)),
            ];
        }

        return $rows;
    }

    /** The person's checkout branch an agent's worktree is compared with, or null when the project follows no checkout here. */
    public static function base(FactoryInstance $factory): ?string
    {
        $project = $factory->project;
        if (! $project->followsFolder()) {
            return null;
        }
        $branch = trim(Process::path((string) $project->local_path)->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'])->output());

        return $branch !== '' && $branch !== 'HEAD' ? $branch : null;
    }
}
