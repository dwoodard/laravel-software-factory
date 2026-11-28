<?php

namespace App\Workspaces;

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\StepRun;
use App\Models\WorkflowRun;
use App\Operations\OperationException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * A writable copy of a project's code, for the coding tools. A factory has one for its conversations, every workflow
 * run gets its own, and an agent with the Worktrees harness gets its own, so no two of them see each other's files.
 * The factory's and a run's are clones of the project's read-only workspace, kept under storage. An agent's is a git
 * worktree of the person's checkout when the project follows a folder on this machine (a new branch, in a folder under
 * storage, which a local server such as Flock serves at a URL of its own), and a clone otherwise. None is ever the
 * checkout's own working tree or the read-only workspace, so nothing an agent writes or runs here touches the files a
 * person works in. Work leaves it only on its branch, for a person to look at and merge.
 */
final class WorkingCopy
{
    public const MAX_WRITE_BYTES = 200_000;

    public const MAX_OUTPUT_CHARS = 6000;

    /** An existing file this big is not replaced by content under half its size. */
    public const SHRINK_CHECK_BYTES = 400;

    /** The same files the read-only workspace never shows are never written here. */
    public const DENIED_NAMES = ['.env', '.env.*', '*.pem', '*.key', '*.p12', '*.pfx', 'id_rsa*', 'id_ed25519*', 'auth.json', '.npmrc', '.netrc'];

    /** @param  string|null  $worktreeOf  the person's checkout this copy is a git worktree of, or null for a clone */
    /** While a read runs: the private copy of the index its git commands use, so a read never takes the copy's index lock. */
    private ?string $readIndex = null;

    private function __construct(public readonly FactoryInstance $factory, public readonly string $root, public readonly string $branch, private readonly string $home, private readonly ?string $worktreeOf = null) {}

    /** The factory's copy, for its conversations. */
    public static function for(FactoryInstance $factory): self
    {
        return new self($factory, self::base().'/'.$factory->id, 'factory/'.substr((string) $factory->uuid, 0, 8), self::base().'/home/'.$factory->id);
    }

    /**
     * A run's own copy, on a branch named for its work item and run. Run copies live in a folder of their own, not inside
     * the factory's copy, so a factory's tools never see them.
     */
    public static function forRun(WorkflowRun $run): self
    {
        $factory = $run->workItem->factoryInstance;

        return new self($factory, self::base()."/runs/{$factory->id}/{$run->id}", "factory/wi-{$run->work_item_id}-r{$run->id}", self::base().'/home/'.$factory->id);
    }

    /**
     * An agent's own copy, on a branch named for its factory and its handle at the time the copy is made. It is a worktree
     * of the person's checkout when the project follows a folder here, so the branch lands in their repository; otherwise
     * a clone of the workspace like the factory's.
     */
    public static function forAgent(Agent $agent): self
    {
        $factory = $agent->factoryInstance;
        $project = $factory->project;
        $branch = self::agentBranchPrefix($factory).(Str::slug((string) $agent->handle) ?: 'agent-'.$agent->id);

        return new self($factory, self::agentsFolder($factory)."/{$agent->id}", $branch, self::base().'/home/'.$factory->id, $project->followsFolder() ? (string) $project->local_path : null);
    }

    /** What every agent branch of a factory starts with, such as factory/ruckus/. */
    public static function agentBranchPrefix(FactoryInstance $factory): string
    {
        return 'factory/'.(Str::slug((string) $factory->slug) ?: 'factory-'.$factory->id).'/';
    }

    /** Where a factory's agents keep their own copies, one folder per agent id. */
    private static function agentsFolder(FactoryInstance $factory): string
    {
        return self::base().'/agents/'.$factory->id;
    }

    /**
     * Remove every agent copy a factory has, for a factory that is going. A worktree's changes are committed to its branch
     * first, so the work stays in the person's repository.
     */
    public static function destroyAgentCopies(FactoryInstance $factory): void
    {
        if (! is_dir(self::agentsFolder($factory))) {
            return;
        }
        foreach (File::directories(self::agentsFolder($factory)) as $dir) {
            (new self($factory, $dir, '', self::base().'/home/'.$factory->id))->destroy();
        }
        @rmdir(self::agentsFolder($factory));
    }

    /**
     * The copy a tool call works in: its run's when it is part of one, the agent's own when it has the Worktrees harness,
     * otherwise the factory's.
     */
    public static function forContext(FactoryInstance $factory, ?StepRun $step, ?Agent $agent = null): self
    {
        return match (true) {
            $step !== null => self::forRun($step->workflowRun),
            $agent !== null && $agent->worksInOwnCopy() => self::forAgent($agent),
            default => self::for($factory),
        };
    }

    public static function base(): string
    {
        return rtrim((string) (config('factory.working_copies_path') ?: storage_path('app/factory/working')), '/');
    }

    public function exists(): bool
    {
        return is_dir($this->root.'/.git') || is_file($this->root.'/.git');
    }

    /** True when the copy is a git worktree of a person's checkout, not a clone. */
    public function isWorktree(): bool
    {
        return is_file($this->root.'/.git');
    }

    /** The branch the copy is on now, which is the one it was made on unless someone switched it. Null without a copy. */
    public function currentBranch(): ?string
    {
        return $this->exists() ? trim($this->git(['rev-parse', '--abbrev-ref', 'HEAD'], $this->root)) : null;
    }

    /**
     * A teammate's own copy, by handle, for an agent with the Worktrees harness to read or bring into its own. Only an
     * agent of the same factory, and only once it has a copy.
     */
    public static function ofTeammate(Agent $reader, string $handle): self
    {
        if (! $reader->hasWorktrees()) {
            throw new OperationException('denied', "Reading a teammate's worktree needs the Worktrees harness (list_worktrees).");
        }
        $mate = Agent::query()->where('factory_id', $reader->factory_id)->where('handle', trim($handle))->first()
            ?? throw new OperationException('not_found', "No teammate \"{$handle}\". list_worktrees shows who has a worktree.");
        $copy = self::forAgent($mate);
        if (! $mate->worksInOwnCopy() || ! $copy->exists()) {
            throw new OperationException('not_found', "{$mate->name} has no worktree yet, so there is nothing of theirs to read.");
        }

        return $copy;
    }

    /** What a read tool reads: a teammate's worktree when one is named, otherwise the agent's own copy or the snapshot. */
    public static function readerOf(FactoryInstance $factory, ?StepRun $step, Agent $agent, ?string $worktree): Workspace
    {
        if ($worktree === null || trim($worktree) === '') {
            return self::reader($factory, $step, $agent);
        }
        if ($step !== null) {
            throw new OperationException('invalid', "A run reads only its own copy, not a teammate's worktree.");
        }

        return Workspace::at(self::ofTeammate($agent, $worktree)->root);
    }

    /**
     * Bring another copy's committed work into this one: the other's branch is fetched from its folder and merged. This
     * copy must have nothing uncommitted, so nothing the agent did not mean to keep (a file a check rebuilt) is committed
     * on the way. A merge that conflicts is undone and the conflicting files are named.
     * Work the other has not committed does not come with it.
     *
     * @return array{branch: string, commits: list<string>, files: list<array{path: string, insertions: int, deletions: int}>}
     */
    public function mergeFrom(self $other): array
    {
        $this->prepare();
        $branch = (string) $other->currentBranch();
        if (($left = $this->status()) !== '') {
            throw new OperationException('invalid', "Your worktree has uncommitted changes, so nothing was brought in:\n".Str::limit($left, 600)
                ."\nCommit what you mean to keep with commit_work. A file a check only rebuilt is not your work: put it back with git checkout -- <file> in bash before you bring the branch in.");
        }
        $before = $this->head();
        $this->git(['fetch', '--quiet', $other->root, $branch], $this->root);

        $merged = Process::path($this->root)->env(['GIT_TERMINAL_PROMPT' => '0', 'GIT_CONFIG_NOSYSTEM' => '1'])->timeout(300)
            ->run(['git', '-c', 'user.name=Software Factory', '-c', 'user.email=factory@localhost', '-c', 'commit.gpgsign=false', 'merge', '--no-edit', '--no-verify', 'FETCH_HEAD']);
        if (! $merged->successful()) {
            $conflicts = trim($this->git(['diff', '--name-only', '--diff-filter=U'], $this->root));
            Process::path($this->root)->run(['git', 'merge', '--abort']);
            throw new OperationException('invalid', "{$branch} does not merge cleanly into your worktree".($conflicts !== '' ? ', in: '.str_replace("\n", ', ', $conflicts) : ': '.trim($merged->errorOutput() ?: $merged->output()))
                .'. Nothing was changed. Tell the teammate which files clash, or check their work by reading it with worktree set.');
        }

        $commits = array_values(array_filter(explode("\n", trim($this->git(['log', '--oneline', '--no-merges', "{$before}..HEAD"], $this->root)))));

        return ['branch' => $branch, 'commits' => $commits, 'files' => $this->filesSince($before)];
    }

    /** What the read tools read: the copy the agent writes in once there is one, otherwise the project's snapshot. */
    public static function reader(FactoryInstance $factory, ?StepRun $step = null, ?Agent $agent = null): Workspace
    {
        $copy = self::forContext($factory, $step, $agent);

        return $copy->exists() ? Workspace::at($copy->root) : Workspace::for($factory->project);
    }

    /** Make the copy from the project's workspace, on a branch of its own. Does nothing when it is already there. */
    public function prepare(): void
    {
        if ($this->exists()) {
            return;
        }
        if ($this->worktreeOf !== null) {
            $this->addWorktree($this->worktreeOf);

            return;
        }

        $source = Workspace::for($this->factory->project);
        if (! $source->exists()) {
            throw new OperationException('not_found', 'This project has no workspace yet, so there is nothing to make a working copy from. A project owner can prepare it with: php artisan factory:workspace <project>');
        }

        @mkdir(dirname($this->root), 0775, true);
        $this->git(['clone', '--no-hardlinks', '--', $source->root, $this->root], dirname($this->root));
        $this->git(['checkout', '-b', $this->branch], $this->root);
    }

    /**
     * A worktree of the person's checkout on the copy's branch: the branch as it is when it is already there (an agent's
     * earlier work), otherwise a new one from the checkout's current commit, or an empty one when it has no commits yet.
     * Only the checkout's git folder gains the branch and the worktree's entry; its files are not touched.
     */
    private function addWorktree(string $checkout): void
    {
        @mkdir(dirname($this->root), 0775, true);
        $this->git(['worktree', 'prune'], $checkout);
        $has = fn (string $ref): bool => Process::path($checkout)->run(['git', 'rev-parse', '--verify', '--quiet', $ref])->successful();

        $this->git(match (true) {
            $has("refs/heads/{$this->branch}") => ['worktree', 'add', '--quiet', $this->root, $this->branch],
            $has('HEAD') => ['worktree', 'add', '--quiet', '-b', $this->branch, $this->root, 'HEAD'],
            default => ['worktree', 'add', '--quiet', '--orphan', '-b', $this->branch, $this->root],
        }, $checkout);
    }

    /** The commit the copy is on: the workspace's commit right after prepare(). */
    public function head(): string
    {
        return trim($this->git(['rev-parse', 'HEAD'], $this->root));
    }

    /**
     * Remove the copy with everything in it. Only ever a folder named by a factory id directly inside the working copies
     * folder, or one named by a run or agent id directly inside that factory's folder of run or agent copies. A worktree's
     * changes are committed to its branch first and the worktree is taken off the person's checkout, so its branch and
     * the agent's work stay in their repository.
     */
    public function destroy(): bool
    {
        $factoryCopy = dirname($this->root) === self::base();
        $runCopy = dirname($this->root) === self::base().'/runs/'.$this->factory->id;
        $agentCopy = dirname($this->root) === self::agentsFolder($this->factory);
        if (! is_dir($this->root) || ! ctype_digit(basename($this->root)) || ! ($factoryCopy || $runCopy || $agentCopy)) {
            return false;
        }

        if ($agentCopy && $this->isWorktree()) {
            // A worktree whose work could not be committed is left where it is, rather than lose that work.
            try {
                $checkout = dirname(trim($this->git(['rev-parse', '--path-format=absolute', '--git-common-dir'], $this->root)));
                $this->commitAll('Work left in the factory\'s worktree when it was removed');
                $this->git(['worktree', 'remove', '--force', $this->root], $checkout);
            } catch (OperationException) {
                return false;
            }

            return true;
        }

        return File::deleteDirectory($this->root);
    }

    /**
     * @param  bool  $whole  the writer means the content to be the whole file, as a person saving it in an editor does,
     *                       so a much shorter file is not taken for a model's mistake
     * @return array{path: string, bytes: int, created: bool}
     */
    public function write(string $path, string $content, bool $whole = false): array
    {
        $this->prepare();
        $path = $this->relative($path);
        if (strlen($content) > self::MAX_WRITE_BYTES) {
            throw new OperationException('invalid', 'That is too much for one file ('.self::MAX_WRITE_BYTES.' bytes at most). Write it in parts with edit_file.');
        }

        $target = $this->target($path);
        $created = ! is_file($target);
        // A model that means to change a few lines sometimes sends only those lines, which would throw the rest away.
        if (! $whole && ! $created && ($had = (int) filesize($target)) >= self::SHRINK_CHECK_BYTES && strlen($content) < $had / 2) {
            throw new OperationException('invalid', "Not written: {$path} has {$had} bytes and this content has ".strlen($content).', so most of the file would be lost. write_file replaces the whole file and never keeps what you leave out. To change part of it, use edit_file with the exact text to replace and its replacement.');
        }
        file_put_contents($target, $content);
        // Told to git without staging it, so the read tools list and search the new file.
        $created && $this->git(['add', '--intent-to-add', '--', $path], $this->root);

        return ['path' => $path, 'bytes' => strlen($content), 'created' => $created];
    }

    /** @return array{path: string, replaced: int} */
    public function edit(string $path, string $old, string $new, bool $all = false): array
    {
        $this->prepare();
        $path = $this->relative($path);
        $target = $this->target($path);
        if (! is_file($target)) {
            throw new OperationException('not_found', "No such file: {$path}. Create it with write_file.");
        }
        if ($old === '') {
            throw new OperationException('invalid', 'Give the exact text to replace.');
        }

        $content = (string) file_get_contents($target);
        $found = substr_count($content, $old);
        if ($found === 0) {
            throw new OperationException('invalid', 'That text is not in the file. Read the file again and copy the text exactly, with its spaces and line breaks.');
        }
        if ($found > 1 && ! $all) {
            throw new OperationException('invalid', "That text is in the file {$found} times. Give more of the text around it so it is found once, or set replace_all.");
        }

        $updated = $all ? str_replace($old, $new, $content) : substr_replace($content, $new, (int) strpos($content, $old), strlen($old));
        if (strlen($updated) > self::MAX_WRITE_BYTES) {
            throw new OperationException('invalid', 'The file would be too large after this change.');
        }
        file_put_contents($target, $updated);

        return ['path' => $path, 'replaced' => $all ? $found : 1];
    }

    /**
     * Run one shell command in the copy. The command is a model's text, so the caller must have a person's approval for
     * exactly this command first. It runs with none of the server's environment: no keys, no database settings, and a
     * home folder of its own.
     *
     * @return array{exit_code: int|null, output: string, truncated: bool, timed_out: bool}
     */
    public function run(string $command, int $timeout = 120): array
    {
        $this->prepare();
        $home = $this->home;
        @mkdir($home, 0775, true);
        // A temporary folder of the copy's own, inside its .git where no tool writes and which goes when the copy goes. With
        // none set, every copy shared the system's, and a tool that caches there (PHPStan) used another copy's paths.
        $tmp = ($this->isWorktree() ? trim($this->git(['rev-parse', '--absolute-git-dir'], $this->root)) : $this->root.'/.git').'/factory-tmp';

        return self::runIn($this->root, $command, $timeout, $home, $tmp);
    }

    /**
     * Run a check the project's owner set to run in their own checkout (its command starts with "checkout:"), such as
     * seeding the database or deploying to a device, which needs the checkout's .env. Only an owner's exact command gets
     * here; the agent never reads the .env, the command does. It runs with the same stripped environment as in a copy.
     *
     * @return array{exit_code: int|null, output: string, truncated: bool, timed_out: bool}
     */
    public function runInCheckout(string $command, int $timeout = 120): array
    {
        $project = $this->factory->project;
        if (! $project->followsFolder()) {
            throw new OperationException('invalid', 'This project has no checkout on this machine, so a checkout: check cannot run.');
        }
        @mkdir($this->home, 0775, true);

        // The agent's own folder, so a check can leave a file (a screenshot) where the agent can open it.
        return self::runIn((string) $project->local_path, $command, $timeout, $this->home, $this->home.'/checkout-tmp', ['FACTORY_COPY' => $this->root]);
    }

    /**
     * One shell command in a folder with none of the server's environment but a home, a temporary folder and a PATH.
     *
     * @param  array<string, string>  $extra  more variables to give the command, such as where the agent's folder is
     * @return array{exit_code: int|null, output: string, truncated: bool, timed_out: bool}
     */
    private static function runIn(string $dir, string $command, int $timeout, string $home, string $tmp, array $extra = []): array
    {
        @mkdir($tmp, 0775, true);

        // Every variable the server has is taken away, then the few a command needs are given back.
        $env = array_fill_keys(array_keys(getenv()), false);
        // The PHP that runs the server comes first, so `php` in a check is that PHP even where `php` on the PATH is a shim
        // that needs the server user's own home (Flock's does). The places tools such as just install to come after it.
        $path = implode(PATH_SEPARATOR, array_unique([dirname(PHP_BINARY), ...explode(PATH_SEPARATOR, (string) getenv('PATH')), '/opt/homebrew/bin', '/usr/local/bin']));
        $env = $extra + ['PATH' => $path, 'HOME' => $home, 'TMPDIR' => $tmp, 'LANG' => 'C.UTF-8', 'GIT_TERMINAL_PROMPT' => '0', 'CI' => '1', 'NO_COLOR' => '1', 'TERM' => 'dumb'] + $env;

        try {
            $result = Process::path($dir)->env($env)->timeout(max(1, min(600, $timeout)))->run(['/bin/sh', '-c', $command]);
        } catch (ProcessTimedOutException $e) {
            return ['exit_code' => null, 'output' => self::clip((string) $e->result->output().$e->result->errorOutput())[0], 'truncated' => true, 'timed_out' => true];
        }

        [$output, $truncated] = self::clip(trim($result->output()."\n".$result->errorOutput()));

        return ['exit_code' => $result->exitCode(), 'output' => $output, 'truncated' => $truncated, 'timed_out' => false];
    }

    /**
     * What changed in the copy since a commit, new files included: each file with its added and removed lines, and the
     * unified diff in parts a model can read. A path narrows the diff (not the file list) to one file, and $from is where in
     * the diff a part starts, so a long diff is read in turns. Files that usually hold secrets are left out.
     *
     * @return array{base: string, files: list<array{path: string, insertions: int, deletions: int}>, insertions: int, deletions: int, diff: string, truncated: bool, next: int|null}
     */
    public function diff(?string $base = null, int $maxChars = self::MAX_OUTPUT_CHARS, ?string $path = null, int $from = 0): array
    {
        $this->prepare();

        return $this->reading(fn () => $this->diffOf($base ?? 'HEAD', $maxChars, $path, $from));
    }

    /**
     * @return array{base: string, files: list<array{path: string, insertions: int, deletions: int}>, insertions: int, deletions: int, diff: string, truncated: bool, next: int|null}
     */
    private function diffOf(string $base, int $maxChars, ?string $path, int $from): array
    {
        $since = $this->since($base);
        $files = $this->changedFiles($since);

        $paths = array_column($files, 'path');
        if ($path !== null) {
            $path = $this->relative($path);
            in_array($path, $paths, true) || throw new OperationException('not_found', "{$path} has not changed. The changed files are in the list.");
            $paths = [$path];
        }

        $diff = $paths === [] ? '' : $this->git(['diff', $since, '--', ...$paths], $this->root);
        $total = mb_strlen($diff);
        $from = max(0, min($from, $total));
        $next = $from + $maxChars < $total ? $from + $maxChars : null;
        $part = mb_substr($diff, $from, $maxChars);

        return [
            'base' => $base, 'files' => $files,
            'insertions' => array_sum(array_column($files, 'insertions')), 'deletions' => array_sum(array_column($files, 'deletions')),
            'diff' => $next === null ? $part : $part."\n[diff cut at character {$next} of {$total}. For the rest, call again with from {$next}, or with path for one file.]",
            'truncated' => $next !== null, 'next' => $next,
        ];
    }

    /**
     * The files changed since a commit, new files included and files that usually hold secrets left out.
     *
     * @return list<array{path: string, insertions: int, deletions: int}>
     */
    private function changedFiles(string $base): array
    {
        // New files are told to git without staging their content, so the diff shows them.
        $this->git(['add', '--all', '--intent-to-add'], $this->root);

        $files = [];
        foreach (explode("\n", trim($this->git(['diff', '--numstat', $base, '--'], $this->root))) as $line) {
            if ($line === '' || count($parts = explode("\t", $line, 3)) < 3 || $this->isDenied($parts[2])) {
                continue;
            }
            $files[] = ['path' => $parts[2], 'insertions' => $parts[0] === '-' ? 0 : (int) $parts[0], 'deletions' => $parts[1] === '-' ? 0 : (int) $parts[1]];
        }

        return $files;
    }

    /**
     * What the agents changed in the copy and not yet committed, for a person who wants it in their own checkout: the
     * branch, the files, and a patch `git apply` takes. Null when there is no copy yet. It never makes one.
     *
     * @return array{branch: string, files: list<array{path: string, insertions: int, deletions: int}>, insertions: int, deletions: int}|null
     */
    public function changes(): ?array
    {
        if (! $this->exists()) {
            return null;
        }
        $files = $this->reading(fn () => $this->changedFiles($this->since('HEAD')));

        return ['branch' => $this->branch, 'files' => $files, 'insertions' => array_sum(array_column($files, 'insertions')), 'deletions' => array_sum(array_column($files, 'deletions'))];
    }

    /** The uncommitted changes as one patch, binary files included and secrets left out. Empty when nothing changed. */
    public function changesPatch(): string
    {
        if (! $this->exists()) {
            return '';
        }

        return $this->reading(function (): string {
            $since = $this->since('HEAD');
            $paths = array_column($this->changedFiles($since), 'path');

            return $paths === [] ? '' : $this->git(['diff', '--binary', $since, '--', ...$paths], $this->root);
        });
    }

    /** What to compare against: the commit, or the empty tree while the copy's branch has no commits yet (a new project). */
    private function since(string $base): string
    {
        // A branch, such as the person's checkout branch, is compared from where this copy's branch left it: commits the
        // branch got since are not this copy's changes, so they never show as this copy undoing them.
        if ($base !== 'HEAD' && ! preg_match('/\A[0-9a-f]{40}\z/', $base)) {
            $fork = Process::path($this->root)->run(['git', 'merge-base', 'HEAD', $base]);
            if ($fork->successful() && ($commit = trim($fork->output())) !== '') {
                return $commit;
            }
        }
        if ($base !== 'HEAD' || Process::path($this->root)->run(['git', 'rev-parse', '--verify', '--quiet', 'HEAD'])->successful()) {
            return $base;
        }

        return trim($this->git(['hash-object', '-t', 'tree', '/dev/null'], $this->root));
    }

    /**
     * Commit everything changed in the copy as one commit, leaving out files that usually hold secrets. Returns the commit,
     * or null when nothing changed.
     */
    public function commitAll(string $message): ?string
    {
        $this->prepare();
        $this->git(['add', '--all'], $this->root);
        foreach (array_filter(explode("\n", trim($this->git(['diff', '--cached', '--name-only'], $this->root))), fn (string $path) => $this->isDenied($path)) as $secret) {
            $this->git(['reset', '-q', '--', $secret], $this->root);
        }
        if (trim($this->git(['diff', '--cached', '--name-only'], $this->root)) === '') {
            return null;
        }

        $this->git(['-c', 'user.name=Software Factory', '-c', 'user.email=factory@localhost', '-c', 'commit.gpgsign=false', 'commit', '-q', '--no-verify', '-m', $message], $this->root);

        return $this->head();
    }

    /**
     * Put the copy back to a commit, dropping everything after it, committed or not. For a change a person turned down or
     * stopped, so the next one does not start on top of it. Only ever a commit this copy already has.
     */
    public function resetTo(string $commit): void
    {
        if (! preg_match('/\A[0-9a-f]{40}\z/', $commit)) {
            throw new OperationException('invalid', 'Not a commit.');
        }
        $this->git(['reset', '-q', '--hard', $commit], $this->root);
        $this->git(['clean', '-q', '-fd'], $this->root);
    }

    /**
     * The files changed since a base, committed or not, each with its line counts.
     *
     * @return list<array{path: string, insertions: int, deletions: int}>
     */
    public function filesSince(string $base): array
    {
        return $this->reading(fn () => $this->changedFiles($this->since($base)));
    }

    /**
     * Run a read against a private copy of the index. Listing changes tells git about new files, which writes the index;
     * on the copy's own index that needs its lock, so a page load could fail while an agent's git command held it, and
     * it left those entries behind in the agent's index.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function reading(callable $read): mixed
    {
        if ($this->readIndex !== null) {
            return $read();
        }

        $index = trim($this->git(['rev-parse', '--path-format=absolute', '--git-path', 'index'], $this->root));
        $copy = (string) tempnam(sys_get_temp_dir(), 'lsf-index-');
        is_file($index) ? copy($index, $copy) : @unlink($copy);
        $this->readIndex = $copy;

        try {
            return $read();
        } finally {
            $this->readIndex = null;
            @unlink($copy);
        }
    }

    /**
     * The commits on this copy's branch since a base (for a branch, since the two parted), newest first, merges left out.
     *
     * @return list<string> full commit ids
     */
    public function commitsSince(string $base): array
    {
        if (! $this->exists()) {
            return [];
        }
        $since = $this->since($base);
        $out = Process::path($this->root)->run(['git', 'log', '--no-merges', '--format=%H', "{$since}..HEAD"]);

        return $out->successful() ? array_values(array_filter(explode("\n", trim($out->output())))) : [];
    }

    /**
     * The commits made in this copy itself, from its own record of what happened in it: a commit by commit_work or by git
     * commit, not one brought in from another branch by a merge or a fast-forward.
     *
     * @return list<string> full commit ids
     */
    public function commitsMadeHere(): array
    {
        if (! $this->exists()) {
            return [];
        }
        $out = Process::path($this->root)->run(['git', 'reflog', '--format=%H %gs', 'HEAD']);
        $made = [];
        foreach (explode("\n", trim($out->output())) as $line) {
            [$id, $what] = array_pad(explode(' ', $line, 2), 2, '');
            preg_match('/\Acommit( \((initial|amend)\))?:/', $what) && $made[] = $id;
        }

        return array_values(array_unique($made));
    }

    /** The commits since a base as one mailbox patch, which `git am` applies. */
    public function patch(string $base): string
    {
        return $this->git(['format-patch', '--stdout', "{$base}..HEAD"], $this->root);
    }

    private function isDenied(string $path): bool
    {
        $name = basename($path);
        foreach (self::DENIED_NAMES as $pattern) {
            if (fnmatch($pattern, $name) && ! in_array($name, ['.env.example', '.env.sample', '.env.dist'], true)) {
                return true;
            }
        }

        return false;
    }

    /** What has changed in the copy since it was made, for a person deciding whether to take it. */
    public function status(): string
    {
        return $this->exists() ? trim($this->git(['status', '--short'], $this->root)) : '';
    }

    /** @return array{0: string, 1: bool} the end of long output is what matters most, so the start is what is cut */
    private static function clip(string $output): array
    {
        // Colour codes, which some tools print whatever they are told, are noise to a model and a person reading a diff.
        $output = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output);

        return mb_strlen($output) > self::MAX_OUTPUT_CHARS ? ['[earlier output cut]'."\n".mb_substr($output, -self::MAX_OUTPUT_CHARS), true] : [$output, false];
    }

    /**
     * The full path of a file in the copy, for a person to look at. The same checks as a write: no parent steps, no
     * dot-git, no secret names, and a link that leads outside the copy is refused.
     */
    public function fileToRead(string $path): string
    {
        $relative = $this->relative($path);
        $root = (string) realpath($this->root);
        $real = realpath($this->root.'/'.$relative);

        if ($real === false || ! is_file($real)) {
            throw new OperationException('not_found', 'That file is not in this copy. It may have been deleted on this branch.');
        }
        if (! str_starts_with($real, $root.'/') || str_contains(substr($real, strlen($root)), '/.git/')) {
            throw new OperationException('denied', 'That path is not available.');
        }

        return $real;
    }

    /** A normal relative path that is not a secret. No absolute paths, no parent steps, no dot-git. */
    private function relative(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/') || str_starts_with($path, ':')) {
            throw new OperationException('invalid', 'Use a path inside the project, such as "app/Models/Order.php".');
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

        $name = (string) end($parts);
        foreach (self::DENIED_NAMES as $pattern) {
            if (fnmatch($pattern, $name) && ! in_array($name, ['.env.example', '.env.sample', '.env.dist'], true)) {
                throw new OperationException('denied', 'That file usually holds secrets, so it is not written here.');
            }
        }

        return $parts === [] ? throw new OperationException('invalid', 'Name a file.') : implode('/', $parts);
    }

    /** The full path to write, with its folder made and proven to be inside the copy. A link pointing outside is refused. */
    private function target(string $relative): string
    {
        $root = (string) realpath($this->root);
        $folder = $this->root.'/'.dirname($relative);
        is_dir($folder) || @mkdir($folder, 0775, true);
        $real = realpath($folder);

        if ($real === false || ($real !== $root && ! str_starts_with($real, $root.'/'))) {
            throw new OperationException('denied', 'That path is not available.');
        }

        $target = $real.'/'.basename($relative);
        if (is_link($target) || is_dir($target)) {
            throw new OperationException('denied', 'That path is not a file that can be written.');
        }

        return $target;
    }

    /** @param list<string> $args */
    private function git(array $args, string $cwd): string
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0', 'GIT_CONFIG_NOSYSTEM' => '1'] + ($this->readIndex !== null ? ['GIT_INDEX_FILE' => $this->readIndex] : []);
        $result = Process::path($cwd)->env($env)->timeout(300)->run(['git', ...$args]);
        if (! $result->successful()) {
            throw new OperationException('invalid', 'git failed: '.trim($result->errorOutput() ?: $result->output()));
        }

        return $result->output();
    }
}
