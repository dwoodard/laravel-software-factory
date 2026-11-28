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
    'a pipe into a reader still reads' => ['git log | head -5', [['Shows recent commits, and passes the result to head', 'reads']]],
    'network' => ['curl https://example.com', [['Fetches https://example.com from the network', 'network']]],
    'git push' => ['git push origin main', [['Sends commits to the remote', 'network']]],
    'unknown is never guessed' => ['frobnicate --all', [['Not a command this factory knows. Read it yourself', 'unknown']]],
]);

test('splitting keeps every character and ignores separators inside quotes', function () {
    $command = "sed -n '1,2p' a.html; echo \"x; y\" && grep -E 'a|b' a.html || true";

    expect(CommandExplainer::split($command))->toBe(["sed -n '1,2p' a.html;", 'echo "x; y" &&', "grep -E 'a|b' a.html ||", 'true']);
});

test('output thrown away is not a write', function () {
    expect(CommandExplainer::explain('ls roku_app 2>/dev/null')[0]['effect'])->toBe('reads')
        ->and(CommandExplainer::explain('git log 2>&1')[0]['effect'])->toBe('reads')
        ->and(CommandExplainer::explain('ls > files.txt')[0]['effect'])->toBe('changes');
});

test('only a command that reads, inside the folder and away from secrets, runs without asking', function (string $command, bool $unasked) {
    expect(CommandExplainer::runsUnasked($command))->toBe($unasked);
})->with([
    'status and log' => ['git status --short && git log --oneline -3', true],
    'list, errors thrown away' => ['ls roku_app roku_app/images public/design 2>/dev/null', true],
    'read a file' => ['head -n 20 app/Models/User.php', true],
    'search named files' => ['grep -n "Route" routes/web.php', true],
    'find names' => ['find resources -name "*.vue"', true],
    'file types and sizes' => ['git status --short && git log --oneline -3 && ls roku_app/images public/design/roku && file roku_app/images/*.png', true],
    'file on a secret' => ['file .env', false],
    'the example env' => ['cat .env.example', true],
    'a secret' => ['cat .env', false],
    'a key' => ['cat storage/oauth-private.key', false],
    'a secret through git' => ['git show HEAD:.env', false],
    'a whole tree search' => ['grep -rn password .', false],
    'rg searches the tree' => ['rg password', false],
    'outside the folder' => ['cat ../../.env.example', false],
    'an absolute path' => ['ls /Users/dustin', false],
    'home' => ['ls ~/.ssh', false],
    'a variable' => ['echo $HOME', false],
    'a command inside' => ['echo `whoami`', false],
    'a pipe into head' => ['git log | head', true],
    'a pipe into readers' => ['grep -n Route routes/web.php | grep get | wc -l', true],
    'a pipe into a shell' => ['git log | sh', false],
    'a pipe into a file writer' => ['git log | tee log.txt', false],
    'a pipe with no spaces' => ['git log|sh', false],
    'a pipe of stderr' => ['git log |& head', false],
    'a pipe inside quotes is a pattern' => ['grep -n "a|b" routes/web.php', true],
    'the approval that asked' => ['grep -rln "factory_id" database/migrations; grep -rn "factory_notifications\\|factory_decisions" database/migrations | head; sed -n 1,60p app/Console/Commands/FactoryToken.php; sed -n 20,120p routes/api.php', true],
    'a search of a named folder' => ['grep -rn Route routes app/Http', true],
    'a search with -e names its folder' => ['grep -rn -e Route routes', true],
    'a search with no folder is the whole tree' => ['grep -rn password', false],
    'a search of the top' => ['grep -rn password ./', false],
    'a search where keys are made' => ['grep -rn KEY storage', false],
    'a search of a hidden folder' => ['grep -rn token .git', false],
    'a search of a wildcard' => ['grep -rn password *', false],
    'a search that follows links' => ['grep -Rn password app', false],
    'a search spelled another way' => ['grep -d recurse password app', false],
    'a file read in' => ['wc -l < app.php', false],
    'written to a file' => ['git diff > changes.patch', false],
    'git runs a program' => ['git -c core.fsmonitor=x status', false],
    'git writes a file' => ['git log --output=log.txt', false],
    'a hidden wildcard' => ['cat .e*', false],
    'sed prints lines' => ["sed -n '1,60p' app/Models/User.php", true],
    'sed after a pipe' => ['git show HEAD | sed -n 1,40p', true],
    'sed without -n' => ["sed '1p' app.php", false],
    'sed writes a file' => ["sed -n '1w out.txt' app.php", false],
    'sed runs a command' => ["sed -n '1e whoami' app.php", false],
    'sed in place' => ["sed -i -n '1p' app.php", false],
    'sed on a secret' => ['sed -n 1,5p .env', false],
    'find acts on files' => ['find . -name x -delete', false],
    'changes a branch' => ['git branch new-thing', false],
    'runs code' => ['php artisan test', false],
    'changes files' => ['touch x', false],
    'chained with a change' => ['git status && rm -rf build', false],
]);
