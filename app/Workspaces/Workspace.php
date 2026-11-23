<?php

namespace App\Workspaces;

use App\Models\Project;
use App\Operations\OperationException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use SplFileObject;

/**
 * A server-owned, read-only checkout of one project's source. It is a clone kept under storage, never the live
 * application checkout, and the only way tools reach it. Nothing here runs a command a model wrote: git is called
 * with fixed arguments, and every path is confined to the checkout before it is touched.
 *
 * It knows nothing about any language or framework. Any git repository can be a workspace.
 */
final class Workspace
{
    // Results are kept small so they fit the context window of a local model (often 8k tokens) with room to spare.
    public const MAX_LIST = 120;

    public const MAX_MATCHES = 25;

    public const MAX_READ_LINES = 200;

    public const MAX_READ_BYTES = 8000;

    public const MAX_FILE_BYTES = 2097152;

    /** Files that usually hold secrets. They are never listed, read or searched, even when tracked. */
    private const DENIED_NAMES = ['.env', '.env.*', '*.pem', '*.key', '*.p12', '*.pfx', 'id_rsa*', 'id_ed25519*', 'auth.json', '.npmrc', '.netrc'];

    private const ALLOWED_NAMES = ['.env.example', '.env.sample', '.env.dist'];

    private function __construct(public readonly string $root, private readonly bool $working = false) {}

    /** The same careful reading, over a factory's working copy. Only WorkingCopy hands one out. */
    public static function at(string $root): self
    {
        return new self($root, working: true);
    }

    public static function for(Project $project): self
    {
        return new self(self::base().'/'.$project->id);
    }

    public function exists(): bool
    {
        return is_dir($this->root.'/.git');
    }

    /** The folder all workspaces live in. */
    public static function base(): string
    {
        return rtrim((string) (config('factory.workspaces_path') ?: storage_path('app/factory/workspaces')), '/');
    }

    /**
     * Remove this project's copy of the code. It only ever removes a folder named by a project id directly inside the
     * workspaces folder, and a link inside it is removed as a link, never followed. Returns false when there was nothing to remove.
     */
    public function destroy(): bool
    {
        if (! is_dir($this->root) || ! ctype_digit(basename($this->root)) || dirname($this->root) !== self::base()) {
            return false;
        }

        return File::deleteDirectory($this->root);
    }

    /**
     * Make the checkout match the source's current default branch. The source is chosen by an operator (the
     * project's repository URL or a path), never by a model.
     *
     * @return string the short commit now checked out
     */
    public function sync(?string $source = null): string
    {
        if (! $this->exists()) {
            if (! $source || str_starts_with($source, '-')) {
                throw new OperationException('invalid', 'A source repository (URL or path) is needed to create the workspace.');
            }

            @mkdir(dirname($this->root), 0775, true);
            $this->run(['git', 'clone', '--no-hardlinks', '--', $source, $this->root], cwd: dirname($this->root));
        } else {
            $this->git(['fetch', '--prune', 'origin', 'HEAD']);
            $this->git(['reset', '--hard', 'FETCH_HEAD']);
        }

        return trim($this->git(['rev-parse', '--short', 'HEAD']));
    }

    /** Which commit this copy is: what the agent is reading is that commit, not the live project. */
    public function snapshot(): string
    {
        if (! $this->exists()) {
            return 'none';
        }

        [$commit, $date] = array_pad(explode(' ', trim($this->git(['log', '-1', '--format=%h %cs'])), 2), 2, '');
        if ($this->working) {
            return "this factory's working copy, started from commit {$commit}. It holds what the coding tools changed, which the project itself does not have";
        }

        return "commit {$commit}, committed {$date}";
    }

    /** True when this is a readable, non-secret file in the workspace. Never throws, so it is safe for checking claims. */
    public function has(string $path): bool
    {
        if (! $this->exists()) {
            return false;
        }

        try {
            $path = $this->relative($path);
            $this->confine($path, directory: false);

            return $path !== '' && ! $this->denied($path);
        } catch (OperationException) {
            return false;
        }
    }

    /**
     * Files and folders under a path, to a depth. Only tracked files are shown, so build output and secrets
     * that are ignored never appear.
     *
     * @return list<string> paths relative to the workspace, folders end in a slash
     */
    public function list(string $path = '', int $depth = 1): array
    {
        $this->require();
        $path = $this->relative($path);
        $this->confine($path, directory: true);
        $depth = max(1, min(3, $depth));
        $prefix = $path === '' ? '' : $path.'/';

        $entries = [];
        foreach (explode("\0", $this->git(['--literal-pathspecs', 'ls-files', '-z', '--', $path === '' ? '.' : $path])) as $file) {
            if ($file === '' || $this->denied($file)) {
                continue;
            }
            $parts = explode('/', substr($file, strlen($prefix)));
            $entries[$prefix.implode('/', array_slice($parts, 0, $depth)).(count($parts) > $depth ? '/' : '')] = true;
        }

        $entries = array_keys($entries);
        sort($entries);

        return array_slice($entries, 0, self::MAX_LIST);
    }

    /** @return array{path: string, start_line: int, end_line: int, total_lines: int, truncated: bool, content: string} */
    public function read(string $path, int $start = 1, int $limit = 120, ?int $maxBytes = null): array
    {
        $maxBytes ??= self::MAX_READ_BYTES;
        $this->require();
        $path = $this->relative($path);
        $real = $this->confine($path, directory: false);

        if ($path === '' || $this->denied($path)) {
            throw new OperationException('denied', 'That file is not available.');
        }
        if (filesize($real) > self::MAX_FILE_BYTES) {
            throw new OperationException('invalid', 'That file is too large to read. Search inside it instead.');
        }
        if (str_contains((string) file_get_contents($real, false, null, 0, 8000), "\0")) {
            throw new OperationException('invalid', 'That file is binary.');
        }

        $start = max(1, $start);
        $limit = max(1, min(self::MAX_READ_LINES, $limit));
        $file = new SplFileObject($real);
        $file->seek(PHP_INT_MAX);
        $last = $file->current();
        $total = $file->key() + ($last === '' || $last === false ? 0 : 1);

        $lines = [];
        $bytes = 0;
        $truncated = false;
        for ($n = $start; $n < $start + $limit && $n <= $total; $n++) {
            $file->seek($n - 1);
            $current = $file->current();
            $line = rtrim(is_string($current) ? $current : '', "\r\n");
            $bytes += strlen($line) + 1;
            if ($bytes > $maxBytes) {
                $truncated = true;
                break;
            }
            $lines[] = $n.': '.$line;
        }

        $end = $start + count($lines) - 1;

        return [
            'path' => $path, 'start_line' => $start, 'end_line' => max($end, $start - 1), 'total_lines' => $total,
            'truncated' => $truncated || $end < $total, 'content' => implode("\n", $lines),
        ];
    }

    /**
     * Search tracked text files.
     *
     * @return array{matches: list<array{path: string, line: int, text: string}>, truncated: bool}
     */
    public function search(string $pattern, string $path = '', bool $literal = true): array
    {
        $this->require();
        $path = $this->relative($path);
        $this->confine($path, directory: null);

        if ($pattern === '' || strlen($pattern) > 200) {
            throw new OperationException('invalid', 'The pattern must be 1 to 200 characters.');
        }

        $result = Process::path($this->root)->env($this->env())->timeout(30)->run([
            'git', '--literal-pathspecs', 'grep', '-n', '-I', '--no-color', '--max-count=5', $literal ? '-F' : '-E', '-e', $pattern, '--', $path === '' ? '.' : $path,
        ]);

        if ($result->exitCode() === 1) {
            return ['matches' => [], 'truncated' => false];
        }
        if (! $result->successful()) {
            throw new OperationException('invalid', 'The search failed. Check the pattern.');
        }

        $matches = [];
        $truncated = false;
        foreach (explode("\n", trim($result->output())) as $row) {
            if (! preg_match('/^(.+?):(\d+):(.*)$/', $row, $m) || $this->denied($m[1])) {
                continue;
            }
            if (count($matches) >= self::MAX_MATCHES) {
                $truncated = true;
                break;
            }
            $matches[] = ['path' => $m[1], 'line' => (int) $m[2], 'text' => mb_substr(trim($m[3]), 0, 140)];
        }

        return ['matches' => $matches, 'truncated' => $truncated];
    }

    private function require(): void
    {
        if (! $this->exists()) {
            throw new OperationException('not_found', 'This project has no workspace yet. A project owner can prepare it with `factory workspace`, or an operator with: php artisan factory:workspace <project> --source=<repository>');
        }
    }

    /** A normal relative path, or an error. No absolute paths, no parent steps, no dot-git. */
    private function relative(string $path): string
    {
        if (str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/') || str_starts_with($path, ':')) {
            throw new OperationException('invalid', 'Use a path inside the project, such as "app/Models".');
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..' || $part === '.git') {
                throw new OperationException('denied', 'That path is not available.');
            }
            if ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /** The real path, proven to be inside the workspace. A symlink pointing outside is refused. */
    private function confine(string $relative, ?bool $directory): string
    {
        $root = realpath($this->root);
        $real = realpath($this->root.'/'.$relative);

        if ($real === false) {
            throw new OperationException('not_found', "No such path: {$relative}");
        }
        if ($real !== $root && ! str_starts_with($real, $root.'/')) {
            throw new OperationException('denied', 'That path is not available.');
        }
        if ($directory === true && ! is_dir($real)) {
            throw new OperationException('invalid', "Not a folder: {$relative}");
        }
        if ($directory === false && ! is_file($real)) {
            throw new OperationException('invalid', "Not a file: {$relative}");
        }

        return $real;
    }

    private function denied(string $path): bool
    {
        $name = basename($path);
        if (in_array($name, self::ALLOWED_NAMES, true)) {
            return false;
        }
        foreach (self::DENIED_NAMES as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }

        return in_array('.git', explode('/', $path), true);
    }

    /** @return array<string, string> */
    private function env(): array
    {
        return ['GIT_TERMINAL_PROMPT' => '0', 'GIT_ALLOW_PROTOCOL' => 'file:https:ssh:git', 'GIT_CONFIG_NOSYSTEM' => '1'];
    }

    /** @param list<string> $args */
    private function git(array $args): string
    {
        return $this->run(['git', ...$args], cwd: $this->root);
    }

    /** @param list<string> $command */
    private function run(array $command, string $cwd): string
    {
        $result = Process::path($cwd)->env($this->env())->timeout(300)->run($command);

        if (! $result->successful()) {
            throw new OperationException('invalid', 'git failed: '.trim($result->errorOutput() ?: $result->output()));
        }

        return $result->output();
    }
}
