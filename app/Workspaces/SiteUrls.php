<?php

namespace App\Workspaces;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The URL a local server serves a folder at, for the links to a person's checkout and each agent's worktree. Flock is the
 * one it knows: it serves every linked site, and every git worktree of one at <branch>.<site>.test. Without Flock, or with
 * factory.flock_binary set to none, there are no links and everything else works the same.
 */
final class SiteUrls
{
    /** Flock's sites and worktrees are asked for at most this often. */
    private const CACHE_SECONDS = 30;

    /** The URL for a folder, or null when nothing serves it. */
    public static function for(string $path): ?string
    {
        $known = self::known();

        return $known[self::normal($path)] ?? null;
    }

    /**
     * Every folder Flock serves, keyed by its real path.
     *
     * @return array<string, string>
     */
    private static function known(): array
    {
        $flock = self::flock();
        if ($flock === null) {
            return [];
        }

        return Cache::remember('factory.site-urls', self::CACHE_SECONDS, function () use ($flock): array {
            $urls = [];
            foreach ([['sites'], ['worktree', 'list']] as $args) {
                $result = Process::timeout(10)->run([$flock, ...$args]);
                $result->successful() && $urls += self::parse($result->output());
            }

            return $urls;
        });
    }

    /**
     * Flock's tables put the URL in a column of its own and the folder last, after a gap of two or more spaces. A folder
     * may have single spaces in it.
     *
     * @return array<string, string>
     */
    public static function parse(string $table): array
    {
        $urls = [];
        foreach (explode("\n", $table) as $line) {
            if (preg_match('#\s(https?://\S+)\s#', $line, $url) && preg_match('#\s{2,}(/[^\n]*?)\s*$#', $line, $path)) {
                $urls[self::normal($path[1])] = $url[1];
            }
        }

        return $urls;
    }

    /** Flock's CLI: the one configured, else the one on the PATH, else where Flock installs it on a Mac. Null when none. */
    private static function flock(): ?string
    {
        $configured = (string) config('factory.flock_binary');
        if ($configured === 'none') {
            return null;
        }
        if ($configured !== '') {
            return is_executable($configured) ? $configured : null;
        }
        $home = (string) (getenv('HOME') ?: '');
        $installed = $home.'/Library/Application Support/Flock/bin/flock';

        return (new ExecutableFinder)->find('flock') ?? (is_executable($installed) ? $installed : null);
    }

    private static function normal(string $path): string
    {
        return rtrim(realpath($path) ?: $path, '/');
    }
}
