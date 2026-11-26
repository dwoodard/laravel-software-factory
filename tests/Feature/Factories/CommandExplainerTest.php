<?php

use App\Support\CommandExplainer;
use Tests\TestCase;

uses(TestCase::class);

test('a command is explained step by step in plain words, with what each step can do', function (string $command, array $expected) {
    expect(array_map(fn (array $s) => [$s['says'], $s['effect']], CommandExplainer::explain($command)))->toBe($expected);
})->with([
    'git status elsewhere' => ['git -C /Users/dustin/projects/other status --short', [['Shows which files are changed or new in /Users/dustin/projects/other', 'reads']]],
    'compare then search' => ['cmp index.html /tmp/x/index.html && grep -n -E "a|b" index.html', [
        ['Checks whether index.html and /tmp/x/index.html are byte for byte the same', 'reads'],
        ['Searches index.html for a|b', 'reads'],
    ]],
    'print lines' => ["sed -n '140,300p' index.html", [['Prints lines 140 to 300 of index.html', 'reads']]],
    'edit in place' => ["sed -i 's/a/b/' app.php", [['Edits app.php in place', 'changes']]],
    'copy' => ['cp index.html /Users/dustin/projects/x/index.html', [['Copies index.html to /Users/dustin/projects/x/index.html', 'changes']]],
    'delete a folder' => ['rm -rf build', [['Deletes build, folders included', 'changes']]],
    'tests run code' => ['php artisan test --filter=Foo', [["Runs the project's tests", 'runs']]],
    'output to a file is a write' => ['echo hi > notes.txt', [['Prints text, and writes the output to notes.txt', 'changes']]],
    'a pipe is not called read-only' => ['ls | sh', [['Lists the files in this folder, and passes the result to another command', 'unknown']]],
    'network' => ['curl https://example.com', [['Fetches https://example.com from the network', 'network']]],
    'git push' => ['git push origin main', [['Sends commits to the remote', 'network']]],
    'unknown is never guessed' => ['frobnicate --all', [['Not a command this factory knows. Read it yourself', 'unknown']]],
]);

test('splitting keeps every character and ignores separators inside quotes', function () {
    $command = "sed -n '1,2p' a.html; echo \"x; y\" && grep -E 'a|b' a.html || true";

    expect(CommandExplainer::split($command))->toBe(["sed -n '1,2p' a.html;", 'echo "x; y" &&', "grep -E 'a|b' a.html ||", 'true']);
});
