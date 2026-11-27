<?php

namespace App\Workspaces;

use App\Models\FactoryInstance;

/**
 * The open GitHub pull requests from a factory's agent branches, for the person to review: what each changes, whether
 * GitHub's checks pass, and where the review stands. Empty when the project does not follow a GitHub checkout here.
 */
final class PullRequests
{
    /**
     * @return list<array{number: int, title: string, url: string, branch: string, base: string, handle: string, draft: bool, review: string|null, checks: 'passing'|'failing'|'pending'|null, files: list<array{path: string, insertions: int, deletions: int, url: string}>, insertions: int, deletions: int, updated_at: string|null}>
     */
    public static function for(FactoryInstance $factory): array
    {
        $project = $factory->project;
        if (! $project->followsFolder()) {
            return [];
        }
        $prefix = WorkingCopy::agentBranchPrefix($factory);

        $rows = [];
        foreach (app(GitHub::class)->pullRequests((string) $project->local_path) as $pr) {
            $branch = (string) ($pr['headRefName'] ?? '');
            if (! str_starts_with($branch, $prefix)) {
                continue;
            }
            $rows[] = [
                'number' => (int) $pr['number'], 'title' => (string) ($pr['title'] ?? ''), 'url' => (string) ($pr['url'] ?? ''),
                'branch' => $branch, 'base' => (string) ($pr['baseRefName'] ?? ''), 'handle' => substr($branch, strlen($prefix)),
                'draft' => (bool) ($pr['isDraft'] ?? false), 'review' => ((string) ($pr['reviewDecision'] ?? '')) ?: null,
                'checks' => self::checks((array) ($pr['statusCheckRollup'] ?? [])),
                // Each file links to its diff on GitHub, which anchors a file at the SHA-256 of its path.
                'files' => array_values(array_map(fn (array $f) => ['path' => (string) $f['path'], 'insertions' => (int) ($f['additions'] ?? 0), 'deletions' => (int) ($f['deletions'] ?? 0),
                    'url' => $pr['url'].'/files#diff-'.hash('sha256', (string) $f['path'])], (array) ($pr['files'] ?? []))),
                'insertions' => (int) ($pr['additions'] ?? 0), 'deletions' => (int) ($pr['deletions'] ?? 0), 'updated_at' => $pr['updatedAt'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * The open pull request from a branch, or null.
     *
     * @return array{number: int, title: string, url: string, branch: string, base: string, handle: string, draft: bool, review: string|null, checks: 'passing'|'failing'|'pending'|null, files: list<array{path: string, insertions: int, deletions: int, url: string}>, insertions: int, deletions: int, updated_at: string|null}|null
     */
    public static function forBranch(FactoryInstance $factory, string $branch): ?array
    {
        foreach (self::for($factory) as $pr) {
            if ($pr['branch'] === $branch) {
                return $pr;
            }
        }

        return null;
    }

    /**
     * One word for GitHub's checks: failing when any failed, pending while any runs, passing when all passed.
     *
     * @param  array<int, array<string, mixed>>  $rollup
     * @return 'passing'|'failing'|'pending'|null
     */
    private static function checks(array $rollup): ?string
    {
        if ($rollup === []) {
            return null;
        }
        $states = array_map(fn (array $c) => strtoupper((string) ($c['conclusion'] ?? '') ?: (string) ($c['state'] ?? $c['status'] ?? '')), $rollup);
        foreach ($states as $s) {
            if (in_array($s, ['FAILURE', 'ERROR', 'CANCELLED', 'TIMED_OUT', 'ACTION_REQUIRED'], true)) {
                return 'failing';
            }
        }
        foreach ($states as $s) {
            if (! in_array($s, ['SUCCESS', 'NEUTRAL', 'SKIPPED'], true)) {
                return 'pending';
            }
        }

        return 'passing';
    }
}
