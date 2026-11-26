<?php

namespace App\Support;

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
        // Output sent to a file is a write, whatever the command.
        $redirect = null;
        foreach ($words as $i => $w) {
            if (preg_match('/\A\d?>>?(.*)\z/', $w, $m)) {
                $redirect = $m[1] !== '' ? $m[1] : ($words[$i + 1] ?? 'a file');
                $words = array_slice($words, 0, $i);
                break;
            }
        }
        // A pipe hands the output to another command, which is explained as a separate step only when it is chained.
        $piped = array_search('|', $words, true);
        $piped !== false && $words = array_slice($words, 0, $piped);
        // Variables set in front of a command do not change what it is.
        while ($words !== [] && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*=/', $words[0])) {
            array_shift($words);
        }

        [$says, $effect] = $words === [] ? ['Does nothing on its own', 'reads'] : self::program($words);
        if ($piped !== false) {
            $says .= ', and passes the result to another command';
            $effect = $effect === 'reads' ? 'unknown' : $effect;
        }
        if ($redirect !== null) {
            return ['says' => "{$says}, and writes the output to {$redirect}", 'effect' => $effect === 'reads' ? 'changes' : $effect];
        }

        return ['says' => $says, 'effect' => $effect];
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
