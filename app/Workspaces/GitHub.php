<?php

namespace App\Workspaces;

use App\Operations\OperationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The project's GitHub repository, through the person's own `gh` login on this machine: its open pull requests, pushing a
 * branch, and opening a draft pull request. Only people's actions call the writing methods; no agent tool reaches them.
 * Without gh, or with factory.gh_binary set to none, there are no pull requests and everything else works the same.
 */
class GitHub
{
    /** A repository's open pull requests are asked for at most this often. */
    private const CACHE_SECONDS = 30;

    /**
     * The open pull requests of the GitHub repository a checkout's origin points at. Empty without gh, without a GitHub
     * origin, or when gh fails.
     *
     * @return list<array<string, mixed>>
     */
    public function pullRequests(string $checkout): array
    {
        $gh = $this->gh();
        if ($gh === null || $this->repository($checkout) === null) {
            return [];
        }

        return Cache::remember($this->cacheKey($checkout), self::CACHE_SECONDS, function () use ($gh, $checkout): array {
            $result = Process::path($checkout)->timeout(20)->run([$gh, 'pr', 'list', '--state', 'open', '--limit', '50', '--json',
                'number,title,url,headRefName,baseRefName,isDraft,reviewDecision,additions,deletions,files,updatedAt,statusCheckRollup']);
            $rows = $result->successful() ? json_decode($result->output(), true) : null;

            return is_array($rows) ? array_values($rows) : [];
        });
    }

    /** Push a branch from a folder to the checkout's GitHub repository, signed in with gh, so no SSH key is needed. */
    public function push(string $checkout, string $folder, string $branch): void
    {
        $gh = $this->gh() ?? throw new OperationException('invalid', 'GitHub CLI (gh) is not installed here, so nothing can be pushed.');
        $repo = $this->repository($checkout) ?? throw new OperationException('invalid', 'This project has no GitHub origin to open a pull request on.');

        $result = Process::path($folder)->timeout(120)->run(['git', '-c', 'credential.helper=', '-c', 'credential.helper=!'.escapeshellarg($gh).' auth git-credential',
            'push', "https://github.com/{$repo}.git", "{$branch}:refs/heads/{$branch}"]);
        if (! $result->successful()) {
            throw new OperationException('invalid', 'The push failed: '.trim($result->errorOutput() ?: $result->output()));
        }
    }

    /**
     * Open a draft pull request from a pushed branch.
     *
     * @return array{number: int, url: string}
     */
    public function open(string $checkout, string $head, string $base, string $title, string $body): array
    {
        $gh = $this->gh() ?? throw new OperationException('invalid', 'GitHub CLI (gh) is not installed here.');
        $result = Process::path($checkout)->timeout(60)->run([$gh, 'pr', 'create', '--draft', '--head', $head, '--base', $base, '--title', $title, '--body', $body]);
        $url = trim($result->output());
        if (! $result->successful() || ! preg_match('#/pull/(\d+)\s*$#', $url, $m)) {
            throw new OperationException('invalid', 'GitHub did not open the pull request: '.trim($result->errorOutput() ?: $url));
        }
        Cache::forget($this->cacheKey($checkout));

        return ['number' => (int) $m[1], 'url' => $url];
    }

    /** owner/name of the GitHub repository a checkout's origin points at, or null when origin is not on GitHub. */
    public function repository(string $checkout): ?string
    {
        $origin = trim(Process::path($checkout)->run(['git', 'remote', 'get-url', 'origin'])->output());

        return preg_match('#github\.com[:/]([\w.-]+/[\w.-]+?)(?:\.git)?/?$#', $origin, $m) ? $m[1] : null;
    }

    private function cacheKey(string $checkout): string
    {
        return 'factory.github.pulls.'.md5($checkout);
    }

    /** gh: the one configured, else the one on the PATH or where Homebrew puts it. Null when none. */
    private function gh(): ?string
    {
        $configured = (string) config('factory.gh_binary');
        if ($configured === 'none') {
            return null;
        }
        if ($configured !== '') {
            return is_executable($configured) ? $configured : null;
        }

        return (new ExecutableFinder)->find('gh', null, ['/opt/homebrew/bin', '/usr/local/bin']);
    }
}
