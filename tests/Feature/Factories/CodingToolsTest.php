<?php

use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

/** @return array{0: User, 1: FactoryInstance, 2: string} an owner, their factory with a prepared workspace, and the source repository */
function codingFactory(bool $on = true): array
{
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);
    $factory = FactoryInstance::factory()->for($project, 'project')->create();
    $lead = $factory->createDefaultAgent();
    $source = sourceRepo('code');
    Workspace::for($project)->sync($source);

    if ($on) {
        foreach (ToolDefinition::query()->whereIn('name', ToolRegistry::OPT_IN)->pluck('id') as $tool) {
            DB::table('factory_agent_tool')->insert(['agent_id' => $lead->id, 'tool_id' => $tool, 'enabled' => true]);
        }
    }

    return [$owner, $factory, $source];
}

function code(FactoryInstance $factory, string $tool, array $input): array
{
    return app(ToolExecutor::class)->execute(ToolRegistry::find($tool), new ToolContext($factory, $factory->lead()), $input);
}

test('no agent starts with the coding tools, and one without them is refused', function () {
    [, $factory] = codingFactory(on: false);

    expect($factory->lead()->tools()->whereIn('name', ToolRegistry::OPT_IN)->count())->toBe(0)
        ->and(code($factory, 'write_file', ['path' => 'a.txt', 'content' => 'x'])['error'])->toContain('not enabled')
        ->and(WorkingCopy::for($factory)->exists())->toBeFalse();
});

test('an agent writes and edits files in the factory\'s own working copy, which the read tools then show, and nothing else changes', function () {
    [, $factory, $source] = codingFactory();
    $copy = WorkingCopy::for($factory);

    $made = code($factory, 'write_file', ['path' => 'app/Farewell.php', 'content' => "<?php\n\nreturn 'bye';\n"]);
    expect($made['created'])->toBeTrue()->and($copy->exists())->toBeTrue()
        ->and(file_get_contents($copy->root.'/app/Farewell.php'))->toContain("'bye'");

    $edited = code($factory, 'edit_file', ['path' => 'app/Greeter.php', 'old_text' => "return 'hello';", 'new_text' => "return 'hi';"]);
    expect($edited['replaced'])->toBe(1);

    // The read tools follow the working copy and say so. The project's snapshot and its source are untouched.
    $read = code($factory, 'read_file', ['path' => 'app/Greeter.php']);
    expect($read['content'])->toContain("return 'hi';")->and($read['snapshot'])->toContain('working copy')
        ->and(code($factory, 'list_files', ['path' => 'app'])['entries'])->toContain('app/Farewell.php')
        ->and(code($factory, 'search_files', ['pattern' => 'bye'])['matches'][0]['path'])->toBe('app/Farewell.php')
        ->and(file_get_contents(Workspace::for($factory->project)->root.'/app/Greeter.php'))->toContain("return 'hello';")
        ->and(file_get_contents($source.'/app/Greeter.php'))->toContain("return 'hello';")
        ->and(is_file($source.'/app/Farewell.php'))->toBeFalse()
        ->and($copy->status())->toContain('app/Greeter.php');

    // Text that is missing, or there more than once, changes nothing.
    code($factory, 'write_file', ['path' => 'twice.txt', 'content' => "a\na\n"]);
    expect(code($factory, 'edit_file', ['path' => 'app/Greeter.php', 'old_text' => 'nowhere', 'new_text' => 'x'])['error'])->toContain('not in the file')
        ->and(code($factory, 'edit_file', ['path' => 'twice.txt', 'old_text' => 'a', 'new_text' => 'b'])['error'])->toContain('2 times')
        ->and(code($factory, 'edit_file', ['path' => 'twice.txt', 'old_text' => 'a', 'new_text' => 'b', 'replace_all' => true])['replaced'])->toBe(2);
});

test('write_file refuses to replace a file with a small part of it, and says to use edit_file', function () {
    [, $factory] = codingFactory();
    $whole = "<?php\n\n".str_repeat("// a line of the file that is already there\n", 40);
    code($factory, 'write_file', ['path' => 'big.php', 'content' => $whole]);

    $refused = code($factory, 'write_file', ['path' => 'big.php', 'content' => "<?php\n// ... existing content unchanged\n"]);

    expect($refused['error'])->toContain('edit_file')
        ->and(file_get_contents(WorkingCopy::for($factory)->root.'/big.php'))->toBe($whole)
        ->and(code($factory, 'write_file', ['path' => 'big.php', 'content' => $whole."// one more line\n"]))->toHaveKey('bytes');
});

test('writing is confined to the working copy and never touches a secret file', function () {
    [, $factory] = codingFactory();
    $outside = sys_get_temp_dir().'/factory-outside-'.uniqid().'.txt';

    foreach (['../escape.txt', '/etc/hosts', '.git/config', 'a/../../b.txt', '.env', 'keys/new.pem', 'escape.txt/x'] as $path) {
        expect(code($factory, 'write_file', ['path' => $path, 'content' => 'x']))->toHaveKey('error');
    }

    // A link that points out of the copy is not written through.
    $copy = WorkingCopy::for($factory);
    $copy->prepare();
    symlink($outside, $copy->root.'/out.txt');
    symlink(sys_get_temp_dir(), $copy->root.'/outdir');
    expect(code($factory, 'write_file', ['path' => 'out.txt', 'content' => 'x']))->toHaveKey('error')
        ->and(code($factory, 'write_file', ['path' => 'outdir/planted.txt', 'content' => 'x']))->toHaveKey('error')
        ->and(file_exists($outside))->toBeFalse()->and(file_exists(sys_get_temp_dir().'/planted.txt'))->toBeFalse();
});

test('show_diff gives a long diff in parts and one file on its own, and refuses a file that did not change', function () {
    [, $factory] = codingFactory();
    $long = implode("\n", array_map(fn (int $i) => "line {$i} ".str_repeat('x', 60), range(1, 300)))."\n";
    code($factory, 'write_file', ['path' => 'docs/long.md', 'content' => $long]);
    code($factory, 'write_file', ['path' => 'docs/short.md', 'content' => "short\n"]);

    // Read in turns, the parts add up to the whole diff.
    $parts = [];
    $from = 0;
    do {
        $part = code($factory, 'show_diff', ['from' => $from]);
        expect(array_column($part['files'], 'path'))->toEqualCanonicalizing(['docs/long.md', 'docs/short.md']);
        $parts[] = $part['truncated'] ? (string) preg_replace('/\n\[diff cut at .*\]$/', '', $part['diff']) : $part['diff'];
        $from = $part['next'];
    } while ($from !== null && count($parts) < 20);
    expect(count($parts))->toBeGreaterThan(1)->and(implode('', $parts))->toContain('+line 300 ')->toContain('+short');

    // One file: only its diff, with the whole list.
    $one = code($factory, 'show_diff', ['path' => 'docs/short.md']);
    expect($one['diff'])->toContain('+short')->not->toContain('line 1 ')->and($one['truncated'])->toBeFalse()->and($one['files'])->toHaveCount(2);

    expect(code($factory, 'show_diff', ['path' => 'README.md']))->toHaveKey('error')
        ->and(code($factory, 'show_diff', ['path' => '../outside.txt']))->toHaveKey('error')
        ->and(code($factory, 'show_diff', ['path' => '.env']))->toHaveKey('error');
});

test('each copy runs commands with a temporary folder of its own, so a cache there never crosses copies', function () {
    [, $a] = codingFactory();
    [, $b] = codingFactory();
    $copyA = WorkingCopy::for($a);
    $copyB = WorkingCopy::for($b);

    $tmpA = $copyA->run('php -r "echo sys_get_temp_dir();"')['output'];
    $tmpB = $copyB->run('php -r "echo sys_get_temp_dir();"')['output'];

    expect($tmpA)->toBe($copyA->root.'/.git/factory-tmp')->and($tmpB)->toBe($copyB->root.'/.git/factory-tmp')
        ->and(is_dir($tmpA))->toBeTrue()
        // Kept out of the copy's changes.
        ->and($copyA->diff()['files'])->toBe([]);
});

test('a long command asks for approval with a summary that fits, and the person sees and runs the whole command', function () {
    [$owner, $factory] = codingFactory();
    // Code that runs is asked about: a command that only reads would run at once.
    $command = 'php -r '.escapeshellarg('echo "'.str_repeat('a', 600).'";');

    $asked = code($factory, 'bash', ['command' => $command]);
    $approval = ApprovalRequest::query()->findOrFail($asked['approval_id']);
    expect($asked['approval_required'])->toBeTrue()
        ->and(mb_strlen((string) $approval->summary))->toBeLessThanOrEqual(255)->and($approval->summary)->toStartWith("Run in the working copy: php -r 'echo \"aaa")
        ->and(data_get($approval->requested_action, 'arguments.command'))->toBe($command);

    // Approving the cut summary still binds the exact command: a shorter one is asked about again.
    FactoryOperations::for($factory)->decideApproval(Actor::human($owner), $approval, true);
    expect(code($factory, 'bash', ['command' => 'php -r '.escapeshellarg('echo "'.str_repeat('a', 300).'";')])['approval_required'])->toBeTrue()
        ->and(code($factory, 'bash', ['command' => $command])['output'])->toBe(str_repeat('a', 600));
});

test('a command runs only after a person approves that exact command, without the server\'s environment', function () {
    [$owner, $factory] = codingFactory();
    putenv('FACTORY_TEST_SECRET=hunter2');
    $command = 'echo "secret=[$FACTORY_TEST_SECRET]" && cat README.md && pwd';

    $asked = code($factory, 'bash', ['command' => $command]);
    expect($asked['approval_required'])->toBeTrue()->and($asked['summary'])->toContain('Run in the working copy: echo')
        ->and($factory->events()->where('kind', 'code.ran')->count())->toBe(0);

    // Still waiting: asking again does not run it, and a different command needs its own approval.
    expect(code($factory, 'bash', ['command' => $command])['approval_required'])->toBeTrue();
    FactoryOperations::for($factory)->decideApproval(Actor::human($owner), ApprovalRequest::query()->findOrFail($asked['approval_id']), true);
    expect(code($factory, 'bash', ['command' => 'touch other'])['approval_required'])->toBeTrue();

    $ran = code($factory, 'bash', ['command' => $command]);
    expect($ran['exit_code'])->toBe(0)->and($ran['output'])->toContain('secret=[]')->toContain('# code')->toContain((string) realpath(WorkingCopy::for($factory)->root))
        ->and($factory->events()->where('kind', 'code.ran')->count())->toBe(1);

    // The approval was for one run.
    expect(code($factory, 'bash', ['command' => $command])['approval_required'])->toBeTrue();
    putenv('FACTORY_TEST_SECRET');
});

test('deleting a factory removes its working copy', function () {
    [, $factory] = codingFactory();
    code($factory, 'write_file', ['path' => 'a.txt', 'content' => 'x']);
    $root = WorkingCopy::for($factory)->root;
    expect(is_dir($root))->toBeTrue();

    $factory->delete();
    expect(is_dir($root))->toBeFalse();
});

test('a command that only reads inside the copy runs at once, and anything else, or near a secret, waits for a person', function () {
    [, $factory] = codingFactory();

    $ran = code($factory, 'bash', ['command' => 'git status --short && git log --oneline -3 && ls app 2>/dev/null && cat README.md', 'purpose' => 'Look around.']);
    expect($ran)->not->toHaveKey('approval_required')->and($ran['exit_code'])->toBe(0)->and($ran['output'])->toContain('# code')
        ->and(ApprovalRequest::query()->count())->toBe(0)
        ->and($factory->events()->where('kind', 'code.ran')->value('summary'))->toContain('without asking because it only reads');

    foreach (['cat .env', 'grep -r SECRET .', 'cat ../outside.txt', 'cat /etc/hosts', 'ls ~', 'echo $HOME', 'git status | sh', 'ls > out.txt', 'git -c core.pager=sh log', 'cat .e*', 'git show HEAD:.env', 'touch x', 'php artisan test'] as $command) {
        expect(code($factory, 'bash', ['command' => $command])['approval_required'] ?? false)->toBeTrue($command);
    }
});
