<?php

namespace App\Support;

use App\Workspaces\WorkingCopy;

/**
 * Says in plain words what a shell command does, for a person deciding whether to approve it. It knows the common
 * commands an agent asks for and says whether each only reads, changes files, runs code or uses the network. Anything it
 * does not recognise is said to be unrecognised, never guessed, because a person relies on this to say yes.
 *
 * It explains the text of the command, nothing more: it does not run it, and a command can still do more than its
 * explanation says (a test run executes the project's code). The effect is meant to make a person look, not to vouch.
 */
final class CommandExplainer
{
    public const EFFECTS = ['reads', 'changes', 'runs', 'network', 'unknown'];

    /**
     * The command cut into the commands it chains (after ; && || outside quotes), each with what it does.
     *
     * @return list<array{command: string, says: string, effect: string}>
     */
    public static function explain(string $command): array
    {
        return array_map(fn (string $line) => ['command' => $line] + self::one($line), self::split($command));
    }

    /**
     * Broken after each ; && or || that is outside quotes. Every character is kept, separators included.
     *
     * @return list<string>
     */
    public static function split(string $command): array
    {
        $lines = [];
        $current = '';
        $quote = null;
        $length = strlen($command);
        for ($i = 0; $i < $length; $i++) {
            $ch = $command[$i];
            $current .= $ch;
            if ($quote !== null) {
                if ($ch === '\\' && $quote === '"' && $i + 1 < $length) {
                    $current .= $command[++$i];
                } elseif ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
            } elseif ($ch === ';' || (($ch === '&' || $ch === '|') && ($command[$i + 1] ?? '') === $ch)) {
                $ch !== ';' && $current .= $command[++$i];
                $lines[] = trim($current);
                $current = '';
            }
        }
        trim($current) !== '' && $lines[] = trim($current);

        return $lines;
    }

    /** @return array{says: string, effect: string} */
    private static function one(string $line): array
    {
        $words = self::words((string) preg_replace('/\s*(;|&&|\|\|)\z/', '', $line));
        // Output sent to a file is a write, whatever the command. Output thrown away (to /dev/null) or joined with the other
        // stream (2>&1) writes nothing.
        $redirect = null;
        $kept = [];
        for ($i = 0; $i < count($words); $i++) {
            if (! preg_match('/\A\d?>>?(.*)\z/', $words[$i], $m)) {
                $kept[] = $words[$i];

                continue;
            }
            $target = $m[1] !== '' ? $m[1] : ($words[++$i] ?? 'a file');
            if ($target !== '/dev/null' && ! preg_match('/\A&[12]\z/', $target)) {
                $redirect ??= $target;
            }
        }
        // A pipe hands the output to another command. Passed to a command that only reads what it is given, it still only reads.
        [$words, $after] = (fn (array $s) => [$s[0], array_slice($s, 1)])(self::pipeline($kept));
        // Variables set in front of a command do not change what it is.
        while ($words !== [] && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*=/', $words[0])) {
            array_shift($words);
        }

        [$says, $effect] = $words === [] ? ['Does nothing on its own', 'reads'] : self::program($words);
        if ($after !== []) {
            $readers = array_filter($after, fn (array $w): bool => $w !== [] && in_array($w[0], self::PIPE_READERS, true) && self::program($w)[1] === 'reads');
            $known = count($readers) === count($after);
            $says .= ', and passes the result to '.($known ? implode(', then ', array_map(fn (array $w): string => $w[0], $after)) : 'another command');
            $effect = $effect === 'reads' && ! $known ? 'unknown' : $effect;
        }
        if ($redirect !== null) {
            return ['says' => "{$says}, and writes the output to {$redirect}", 'effect' => $effect === 'reads' ? 'changes' : $effect];
        }

        return ['says' => $says, 'effect' => $effect];
    }

    /** The commands that only read and may run without asking, when the rest of the rule holds too. */
    private const READERS = ['ls', 'pwd', 'cat', 'head', 'tail', 'wc', 'file', 'grep', 'egrep', 'sed', 'cmp', 'diff', 'find', 'echo', 'printf', 'test', '[', 'cd', 'git'];

    /** The commands that may take another command's output through a pipe and still only read. */
    private const PIPE_READERS = ['head', 'tail', 'wc', 'grep', 'egrep', 'sed'];

    /** Folders a search may not go through, because files with secrets are made there (keys, caches of settings). */
    private const UNSEARCHED = ['storage', 'vendor', 'node_modules'];

    /** The git commands that only read. */
    private const GIT_READS = ['status', 'diff', 'log', 'show', 'rev-parse', 'ls-files', 'blame', 'grep', 'branch'];

    /**
     * True when an agent's command may run without a person's approval: every step only reads, with a command from a short
     * list, inside the agent's own folder. It never names a file that holds secrets (the copy has its own .env), a path
     * outside the folder, a variable, a command run inside it, a file read from or written to, a search of the whole tree
     * or of a folder where secrets are made, a sed that does more than print lines, a pipe into anything but a reader, or a
     * wildcard that could match a hidden file. Anything else is for a person to read and approve.
     */
    public static function runsUnasked(string $command): bool
    {
        $command = trim($command);
        // No variable, command run inside it, file read in, or control character.
        if ($command === '' || strlen($command) > 1000 || preg_match('/[\$`<\x00-\x1f]/', $command)) {
            return false;
        }
        // Outside quotes, a pipe stands alone between spaces (|| is a chain, not a pipe), so every pipe is one the words show.
        $bare = str_replace('||', ' ', (string) preg_replace('/"(?:\\\\.|[^"\\\\])*"|\'[^\']*\'/', 'q', $command));
        if (preg_match('/[^\s]\||\|[^\s]/', $bare)) {
            return false;
        }
        foreach (self::explain($command) as $step) {
            if ($step['effect'] !== 'reads') {
                return false;
            }
            $words = self::words((string) preg_replace('/\s*(;|&&|\|\|)\z/', '', $step['command']));
            $words = array_values(array_filter($words, fn (string $w): bool => ! preg_match('/\A\d?>>?(\/dev\/null|&[12])?\z/', $w) && $w !== '/dev/null'));
            foreach (self::pipeline($words) as $i => $segment) {
                if (! self::readsSafely($segment, $i > 0)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The words cut at each pipe, one list per command.
     *
     * @param  list<string>  $words
     * @return non-empty-list<list<string>>
     */
    private static function pipeline(array $words): array
    {
        $segments = [[]];
        foreach ($words as $word) {
            if ($word === '|') {
                $segments[] = [];
            } else {
                $segments[array_key_last($segments)][] = $word;
            }
        }

        return $segments;
    }

    /**
     * One command of a pipeline may run unasked: a reader from the list, whose arguments stay inside the folder and away
     * from secrets. A command after a pipe must be one that only reads what it is given.
     *
     * @param  list<string>  $words
     */
    private static function readsSafely(array $words, bool $piped): bool
    {
        if ($words === [] || ! in_array($words[0], $piped ? self::PIPE_READERS : self::READERS, true) || self::program($words)[1] !== 'reads') {
            return false;
        }
        $program = $words[0];
        $args = array_slice($words, 1);
        // git -c and --exec-path can make git run any program, and --output writes a file.
        if ($program === 'git' && (! in_array(collect($args)->first(fn (string $a): bool => ! str_starts_with($a, '-')) ?? '', self::GIT_READS, true)
            || preg_grep('/\A(-c|--config-env.*|--exec-path.*|--output.*|-o)\z/', $args))) {
            return false;
        }
        if (in_array($program, ['grep', 'egrep'], true)) {
            // -R follows links out of the folder, and -d recurse is a recursive search spelled another way.
            if (preg_grep('/\A(-[a-zA-Z]*R[a-zA-Z]*|--dereference-recursive|-d|--directories.*)\z/', $args)) {
                return false;
            }
            // A recursive search reads every file under the folders it names, so it names folders where no secrets are made.
            if (preg_grep('/\A(-[a-zA-Z]*r[a-zA-Z]*|--recursive)\z/', $args) && ! self::searchesSafeFolders($args)) {
                return false;
            }
        }
        // sed prints a range of lines and nothing else: its scripts can also write files (w) and run commands (e).
        if ($program === 'sed' && ! (($args[0] ?? '') === '-n' && preg_match('/\A\d+(,\d+)?p\z/', $args[1] ?? '') && ! preg_grep('/\A-/', array_slice($args, 2)))) {
            return false;
        }
        if ($program === 'find' && preg_grep('/\A-(exec|execdir|ok|okdir|delete|fprint\w*|fls)\z/', $args)) {
            return false;
        }
        foreach ($args as $arg) {
            if (str_starts_with($arg, '/') || str_starts_with($arg, '~') || preg_match('#(\A|/)\.\.(/|\z)#', $arg)) {
                return false;
            }
            foreach (preg_split('#[/:=]#', $arg) ?: [] as $part) {
                if (preg_match('/[*?\[]/', $part) && str_starts_with($part, '.')) {
                    return false;
                }
                foreach (WorkingCopy::DENIED_NAMES as $pattern) {
                    if ($part !== '' && fnmatch($pattern, $part) && ! in_array($part, ['.env.example', '.env.sample', '.env.dist'], true)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * True when a recursive grep names at least one path and each is a plain folder below the top, not hidden, not a
     * wildcard, and not one where secrets are made. With no path, grep searches the whole folder.
     *
     * @param  list<string>  $args
     */
    private static function searchesSafeFolders(array $args): bool
    {
        $plain = [];
        $patternGiven = false;
        for ($i = 0; $i < count($args); $i++) {
            if (in_array($args[$i], ['-e', '-f', '--regexp', '--file'], true)) {
                $patternGiven = true;
                $i++;
            } elseif (in_array($args[$i], ['-A', '-B', '-C', '-m', '--include', '--exclude', '--exclude-dir'], true)) {
                $i++;
            } elseif (! str_starts_with($args[$i], '-')) {
                $plain[] = $args[$i];
            }
        }
        $paths = $patternGiven ? $plain : array_slice($plain, 1);

        return $paths !== [] && collect($paths)->every(function (string $path): bool {
            $path = rtrim((string) preg_replace('#\A(\./)+#', '', $path), '/');

            return $path !== '' && $path !== '.' && ! str_starts_with($path, '.') && ! preg_match('/[*?\[]/', $path)
                && ! in_array(explode('/', $path)[0], self::UNSEARCHED, true);
        });
    }

    /**
     * @param  non-empty-list<string>  $w
     * @return array{0: string, 1: string}
     */
    private static function program(array $w): array
    {
        $args = array_values(array_filter(array_slice($w, 1), fn (string $a) => ! str_starts_with($a, '-')));
        $list = fn (array $items, string $none = 'this folder') => match (count($items)) {
            0 => $none,
            1 => (string) $items[array_key_first($items)],
            default => implode(', ', array_slice($items, 0, -1)).' and '.end($items),
        };
        $has = fn (string $flag) => in_array($flag, $w, true);

        return match (basename($w[0])) {
            'ls' => ['Lists the files in '.$list($args), 'reads'],
            'pwd' => ['Prints the folder it is in', 'reads'],
            'cat', 'head', 'tail', 'less', 'more' => ['Shows the contents of '.$list($args, 'its input'), 'reads'],
            'wc' => ['Counts the lines, words and characters in '.$list($args, 'its input'), 'reads'],
            'file' => ['Says what kind of file '.$list($args, 'a file').' '.(count($args) === 1 ? 'is' : 'are').', such as its image size', 'reads'],
            'grep', 'rg', 'egrep' => self::search($w),
            'sed' => $has('-i') || (bool) preg_grep('/\A-i/', $w)
                ? ['Edits '.$list(array_slice($args, 1), 'a file').' in place', 'changes']
                : ['Prints '.(isset($args[0]) && preg_match('/\A(\d+),(\d+)p\z/', $args[0], $r) ? "lines {$r[1]} to {$r[2]}" : 'parts').' of '.$list(array_slice($args, 1), 'its input'), 'reads'],
            'cmp' => ['Checks whether '.$list($args).' are byte for byte the same', 'reads'],
            'diff' => ['Shows how '.$list($args).' differ', 'reads'],
            'find' => $has('-delete') || $has('-exec') ? ['Finds files under '.($args[0] ?? 'this folder').' and acts on each one', 'unknown'] : ['Finds files under '.($args[0] ?? 'this folder'), 'reads'],
            'echo', 'printf' => ['Prints text', 'reads'],
            'test', '[' => ['Checks a condition, such as whether a file exists', 'reads'],
            'cp' => ['Copies '.$list(array_slice($args, 0, -1), 'files').' to '.(end($args) ?: 'a place'), 'changes'],
            'mv' => ['Moves '.$list(array_slice($args, 0, -1), 'files').' to '.(end($args) ?: 'a place'), 'changes'],
            'rm' => ['Deletes '.$list($args, 'files').($has('-r') || $has('-rf') || $has('-fr') ? ', folders included' : ''), 'changes'],
            'mkdir' => ['Creates the folder '.$list($args, 'a folder'), 'changes'],
            'touch' => ['Creates or updates the file '.$list($args, 'a file'), 'changes'],
            'chmod', 'chown' => ['Changes who may read or run '.$list(array_slice($args, 1), 'files'), 'changes'],
            'git' => self::git($w),
            'composer' => in_array($args[0] ?? '', ['install', 'update', 'require', 'remove'], true) ? ['Installs or changes PHP packages', 'changes'] : ['Runs Composer', 'unknown'],
            'npm', 'pnpm', 'yarn' => in_array($args[0] ?? '', ['install', 'i', 'add', 'remove', 'update', 'ci'], true) ? ['Installs or changes JavaScript packages', 'changes'] : ['Runs a JavaScript tool', 'runs'],
            'php' => ($args[0] ?? '') === 'artisan' && ($args[1] ?? '') === 'test' ? ['Runs the project\'s tests', 'runs'] : ['Runs PHP code: '.$list($args, 'a script'), 'runs'],
            'pest', 'phpunit', 'phpstan', 'pint' => ['Runs '.basename($w[0]).' on the project', 'runs'],
            'node', 'python', 'python3', 'ruby', 'bash', 'sh', 'zsh' => ['Runs a script: '.$list($args, 'from its input'), 'runs'],
            'curl', 'wget' => ['Fetches '.$list($args, 'something').' from the network', 'network'],
            'cd' => ['Moves into '.($args[0] ?? 'the home folder').' for the commands after it', 'reads'],
            default => ['Not a command this factory knows. Read it yourself', 'unknown'],
        };
    }

    /**
     * @param  non-empty-list<string>  $w
     * @return array{0: string, 1: string}
     */
    private static function search(array $w): array
    {
        $rest = array_slice($w, 1);
        // Options that take a value are skipped with their value.
        $plain = [];
        for ($i = 0; $i < count($rest); $i++) {
            if (in_array($rest[$i], ['-e', '-f', '-A', '-B', '-C', '-m', '--include', '--exclude'], true)) {
                $i++;

                continue;
            }
            str_starts_with($rest[$i], '-') || $plain[] = $rest[$i];
        }
        $pattern = $plain[0] ?? 'a pattern';
        $where = array_slice($plain, 1);

        return ['Searches '.($where === [] ? 'its input' : implode(', ', $where))." for {$pattern}", 'reads'];
    }

    /**
     * @param  non-empty-list<string>  $w
     * @return array{0: string, 1: string}
     */
    private static function git(array $w): array
    {
        $rest = array_slice($w, 1);
        $where = '';
        while (($rest[0] ?? '') === '-C' && isset($rest[1])) {
            $where = " in {$rest[1]}";
            $rest = array_slice($rest, 2);
        }
        $sub = $rest[0] ?? '';

        return match ($sub) {
            'status' => ["Shows which files are changed or new{$where}", 'reads'],
            'diff' => ["Shows the changes not yet committed{$where}", 'reads'],
            'log' => ["Shows recent commits{$where}", 'reads'],
            'show' => ["Shows one commit{$where}", 'reads'],
            'rev-parse', 'ls-files', 'blame', 'grep' => ["Reads git's records{$where}", 'reads'],
            'branch' => count($rest) === 1 || in_array($rest[1] ?? '', ['-a', '-v', '--list', '--show-current'], true) ? ["Lists branches{$where}", 'reads'] : ["Creates, renames or deletes a branch{$where}", 'changes'],
            'add' => ["Stages files for the next commit{$where}", 'changes'],
            'commit' => ["Makes a commit{$where}", 'changes'],
            'checkout', 'switch', 'restore' => ["Switches branch or restores files{$where}, which can overwrite changes", 'changes'],
            'reset', 'clean' => ["Throws away changes{$where}", 'changes'],
            'stash' => ["Puts changes aside{$where}", 'changes'],
            'merge', 'rebase', 'cherry-pick' => ["Combines commits{$where}", 'changes'],
            'push' => ["Sends commits to the remote{$where}", 'network'],
            'pull', 'fetch', 'clone' => ["Gets commits from the remote{$where}", 'network'],
            default => ["Runs git {$sub}{$where}. Read it yourself", 'unknown'],
        };
    }

    /**
     * Shell words, with quotes taken off and what is inside them kept as one word.
     *
     * @return list<string>
     */
    private static function words(string $line): array
    {
        preg_match_all('/"((?:\\\\.|[^"\\\\])*)"|\'([^\']*)\'|(\S+)/', $line, $m, PREG_SET_ORDER);

        return array_map(fn (array $x) => ($x[1] ?? '') !== '' ? stripcslashes($x[1]) : (($x[2] ?? '') !== '' ? $x[2] : ($x[3] ?? '')), $m);
    }
}
