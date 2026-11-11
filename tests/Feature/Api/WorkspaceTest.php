<?php

use App\Http\Controllers\Factories\FactoryController;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\Platform\Workspace\ListFiles;
use App\Tools\Platform\Workspace\ReadFile;
use App\Tools\Platform\Workspace\SearchFiles;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use App\Workspaces\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/** A throwaway git repository with ordinary files, secrets, a binary file and a symlink that points outside. */
function sourceRepo(string $name, array $files = []): string
{
    $dir = sys_get_temp_dir().'/lsf-test-'.uniqid().'-'.$name;
    File::ensureDirectoryExists($dir);
    $files += [
        'README.md' => "# {$name}\n", 'app/Greeter.php' => "<?php\n\nclass Greeter\n{\n    public function hello(): string\n    {\n        return 'hello';\n    }\n}\n",
        'docs/guide/intro.md' => "Intro\n", '.env' => "SECRET=hunter2\n", '.env.example' => "SECRET=\n", 'keys/server.pem' => "PRIVATE\n", 'bin/blob.dat' => "ab\0cd",
    ];
    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname("{$dir}/{$path}"));
        file_put_contents("{$dir}/{$path}", $content);
    }
    file_put_contents(dirname($dir).'/outside-'.basename($dir).'.txt', 'OUTSIDE');
    symlink(dirname($dir).'/outside-'.basename($dir).'.txt', "{$dir}/escape.txt");

    foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'one']] as $args) {
        expect(Process::path($dir)->run(['git', ...$args])->successful())->toBeTrue();
    }

    return $dir;
}

function workspaceContext(Project $project, array $enable = ['list_files', 'read_file', 'search_files']): ToolContext
{
    ToolRegistry::sync();
    $factory = FactoryInstance::factory()->for($project, 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['name' => 'Ada']);
    $agent->tools()->sync(ToolDefinition::query()->whereIn('name', $enable)->pluck('id')->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());

    return new ToolContext($factory, $agent, null, User::factory()->create());
}

beforeEach(function () {
    config(['lsf.workspaces_path' => sys_get_temp_dir().'/lsf-ws-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('lsf.workspaces_path'));
});

test('a workspace is a clone made by an operator, and syncing picks up new commits', function () {
    $source = sourceRepo('alpha');
    $project = Project::factory()->create();
    $workspace = Workspace::for($project);

    expect($workspace->exists())->toBeFalse();
    $this->artisan('lsf:workspace', ['project' => (string) $project->id, '--source' => $source])->assertSuccessful();
    expect($workspace->exists())->toBeTrue()->and($workspace->root)->not->toBe($source);

    file_put_contents("{$source}/NEW.md", "new\n");
    Process::path($source)->run(['git', 'add', '-A']);
    Process::path($source)->run(['git', '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'two']);

    expect($workspace->list())->not->toContain('NEW.md');
    $this->artisan('lsf:workspace', ['project' => $project->slug])->assertSuccessful();
    expect($workspace->list())->toContain('NEW.md');

    $this->artisan('lsf:workspace', ['project' => 'nope', '--source' => $source])->assertFailed();
});

test('the tools list, read and search the project source for any repository', function () {
    foreach (['alpha' => 'Greeter', 'beta' => 'Other'] as $name => $class) {
        $project = Project::factory()->create();
        $source = sourceRepo($name, $name === 'beta' ? ['src/Other.py' => "def other():\n    return 1\n"] : []);
        Workspace::for($project)->sync($source);
        $context = workspaceContext($project);
        $executor = app(ToolExecutor::class);

        $listing = $executor->execute(app(ListFiles::class), $context, []);
        expect($listing['snapshot'])->toMatch('/^commit [0-9a-f]{4,}, committed \d{4}-\d{2}-\d{2}$/');
        $top = $listing['entries'];
        expect($top)->toContain('README.md', 'docs/')->not->toContain('docs/guide/intro.md')->not->toContain('.env')->not->toContain('keys/server.pem');
        expect($executor->execute(app(ListFiles::class), $context, ['path' => 'docs', 'depth' => 2])['entries'])->toBe(['docs/guide/intro.md']);

        $file = $name === 'beta' ? 'src/Other.py' : 'app/Greeter.php';
        $read = $executor->execute(app(ReadFile::class), $context, ['path' => $file, 'start_line' => 1, 'limit' => 1]);
        expect($read['snapshot'])->toStartWith('commit ')->and($executor->execute(app(SearchFiles::class), $context, ['pattern' => 'zzz'])['snapshot'])->toStartWith('commit ');
        expect($read['content'])->toStartWith('1: ')->and($read['start_line'])->toBe(1)->and($read['end_line'])->toBe(1)->and($read['total_lines'])->toBe($name === 'beta' ? 2 : 9)->and($read['truncated'])->toBeTrue();
        expect($executor->execute(app(ReadFile::class), $context, ['path' => $file])['truncated'])->toBeFalse();

        $found = $executor->execute(app(SearchFiles::class), $context, ['pattern' => $name === 'beta' ? 'def other' : 'function hello'])['matches'];
        expect($found)->toHaveCount(1)->and($found[0]['path'])->toBe($file)->and($found[0]['line'])->toBeInt();
        expect($executor->execute(app(SearchFiles::class), $context, ['pattern' => 'no-such-text-anywhere'])['matches'])->toBe([]);
        expect($executor->execute(app(SearchFiles::class), $context, ['pattern' => 'h.llo', 'regex' => true])['matches'])->toHaveCount(2);
    }
});

test('the tools refuse secrets, paths outside the checkout, binary files and git internals', function () {
    $project = Project::factory()->create();
    Workspace::for($project)->sync(sourceRepo('gamma'));
    $context = workspaceContext($project);
    $executor = app(ToolExecutor::class);
    $read = fn (string $path) => $executor->execute(app(ReadFile::class), $context, ['path' => $path]);

    foreach (['.env', 'keys/server.pem', '../outside.txt', '/etc/hosts', 'app/../../x', '.git/config', 'escape.txt', 'bin/blob.dat', 'missing.php', 'app'] as $path) {
        expect($read($path)['error'] ?? null)->not->toBeNull("{$path} should be refused");
    }
    expect($read('.env.example')['content'])->toContain('SECRET=');

    // Searching never reveals secrets, even when the text is in a tracked secret file.
    expect($executor->execute(app(SearchFiles::class), $context, ['pattern' => 'hunter2'])['matches'])->toBe([]);
    expect($executor->execute(app(SearchFiles::class), $context, ['pattern' => 'x', 'path' => '../'])['error'] ?? null)->not->toBeNull();
    expect($executor->execute(app(ListFiles::class), $context, ['path' => '/etc'])['error'] ?? null)->not->toBeNull();
});

test('a factory only ever reads its own project, and the tools cannot name another one', function () {
    $mine = Project::factory()->create();
    $theirs = Project::factory()->create();
    Workspace::for($mine)->sync(sourceRepo('mine', ['MINE.md' => 'x']));
    Workspace::for($theirs)->sync(sourceRepo('theirs', ['THEIRS.md' => 'x']));
    $context = workspaceContext($mine);

    $entries = app(ToolExecutor::class)->execute(app(ListFiles::class), $context, [])['entries'];
    expect($entries)->toContain('MINE.md')->not->toContain('THEIRS.md');

    foreach ([ListFiles::class, ReadFile::class, SearchFiles::class] as $class) {
        expect(array_keys(app($class)->rules()))->not->toContain('project', 'project_id', 'workspace', 'root');
    }
});

test('a project with no workspace says what an operator must do, and the tools need to be enabled', function () {
    $project = Project::factory()->create();
    $context = workspaceContext($project);
    $executor = app(ToolExecutor::class);

    expect($executor->execute(app(ListFiles::class), $context, [])['error'])->toContain('lsf:workspace');

    $off = workspaceContext($project, []);
    expect($executor->execute(app(ListFiles::class), $off, [])['error'])->toContain('not enabled');
});

test('the repository inspector preset adds its tools to a limited default list', function () {
    config(['lsf.default_tools' => ['list_pages']]);
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $agent = $factory->createDefaultAgent('repo-inspector');
    $names = $agent->tools()->wherePivot('enabled', true)->pluck('name');

    expect($names)->toContain('list_files', 'read_file', 'search_files')->toContain('create_work_item', 'write_page')->not->toContain('create_cron_job', 'delete_page', 'delete_cron_job', 'update_page');
});

test('the agent pane shows tool activity from structured steps, hides leaked protocol text and reasoning, and only cites files that exist', function () {
    $project = Project::factory()->create();
    Workspace::for($project)->sync(sourceRepo('delta'));
    $context = workspaceContext($project);
    $user = User::factory()->create();
    $conversation = $context->factory->conversations()->create(['agent_id' => $context->agent->id, 'title' => 't']);

    $add = function (string $role, string $content, array $steps = []) use ($conversation, $user) {
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'participant_type' => User::class, 'participant_id' => $user->id,
            'agent' => 'x', 'role' => $role, 'content' => $content, 'attachments' => '[]', 'steps' => json_encode($steps), 'usage' => '[]', 'meta' => '[]',
            'status' => 'completed', 'created_at' => now()->addSeconds(DB::table('agent_conversation_messages')->count()), 'updated_at' => now(),
        ]);
    };

    $add('user', 'What does Greeter do?');
    $add('assistant', "It greets. See `app/Greeter.php:3-5`, app/Greeter.php (lines 6–8), app/Missing.php:1, .env:1 and e.g. docs.\n\nDone.", [
        ['content' => '', 'reasoning' => 'SECRET-REASONING', 'tool_calls' => [
            ['id' => 'a', 'name' => 'read_file', 'arguments' => ['path' => 'app/Greeter.php'], 'result_id' => 'r', 'result' => json_encode(['content' => '1: <?php'])],
            ['id' => 'b', 'name' => 'read_file', 'arguments' => ['path' => 'nope.php'], 'result_id' => 's', 'result' => json_encode(['error' => 'No such path: nope.php'])],
        ]],
    ]);
    $add('user', 'We need to inspect.<|channel|>analysis to=container.exec code<|message|>{"cmd":["ls"]}');
    $add('assistant', 'Looking now.<|channel|>commentary to=functions.read_file<|message|>{"path":"x"}');
    $add('assistant', '<|channel|>analysis<|message|>only a leak');

    $payload = FactoryController::conversationPayload($conversation->fresh());
    $messages = collect($payload['messages']);

    expect($messages)->toHaveCount(3)
        ->and($messages[0]['content'])->toBe('What does Greeter do?')
        ->and($messages[2]['content'])->toBe('Looking now.');

    $answer = $messages[1];
    expect($answer['tools'])->toHaveCount(2)->and($answer['tools'][0]['status'])->toBe('completed')->and($answer['tools'][0]['name'])->toBe('read_file')
        ->and($answer['tools'][1]['status'])->toBe('failed')->and($answer['tools'][1]['summary'])->toContain('No such path');
    expect($answer['citations'])->toBe([
        ['path' => 'app/Greeter.php', 'start' => 3, 'end' => 5],
        ['path' => 'app/Greeter.php', 'start' => 6, 'end' => 8],
    ]);

    expect(json_encode($payload))->not->toContain('SECRET-REASONING')->not->toContain('<|channel|>');
});

test('work item titles are plain text however they were written', function () {
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $ops = FactoryOperations::for($factory);
    $actor = Actor::system();

    expect($ops->workItemCreate($actor, ['title' => "**Files that register tools**\nmore"])->title)->toBe('Files that register tools')
        ->and($ops->workItemCreate($actor, ['title' => '## Measure `ToolRegistry::all()` cost'])->title)->toBe('Measure ToolRegistry::all() cost')
        ->and($ops->workItemCreate($actor, ['title' => '- Fix the flaky test'])->title)->toBe('Fix the flaky test');
});

test('the file tools take several paths or patterns in one call, share a size budget, and report each failure on its own', function () {
    $project = Project::factory()->create();
    Workspace::for($project)->sync(sourceRepo('batch'));
    $context = workspaceContext($project);
    $executor = app(ToolExecutor::class);

    $read = $executor->execute(app(ReadFile::class), $context, ['files' => [['path' => 'README.md'], ['path' => 'app/Greeter.php', 'limit' => 2], ['path' => '.env'], ['path' => 'missing.txt']]]);
    expect($read['snapshot'])->toStartWith('commit ')->and($read['files'])->toHaveCount(4)
        ->and($read['files'][0]['content'])->toStartWith('1: # batch')->and($read['files'][1]['end_line'])->toBe(2)
        ->and($read['files'][2])->toHaveKey('error')->and($read['files'][3])->toHaveKey('error');
    expect($executor->execute(app(ReadFile::class), $context, [])['error'] ?? null)->not->toBeNull();

    $listing = $executor->execute(app(ListFiles::class), $context, ['paths' => ['app', 'docs', '/etc'], 'depth' => 2]);
    expect($listing['results'][0]['entries'])->toBe(['app/Greeter.php'])->and($listing['results'][1]['entries'])->toBe(['docs/guide/intro.md'])->and($listing['results'][2])->toHaveKey('error');

    $found = $executor->execute(app(SearchFiles::class), $context, ['patterns' => ['function hello', 'Intro', 'no-such-text']]);
    expect(array_column($found['results'], 'pattern'))->toBe(['function hello', 'Intro', 'no-such-text'])
        ->and($found['results'][0]['matches'][0]['path'])->toBe('app/Greeter.php')->and($found['results'][1]['matches'][0]['path'])->toBe('docs/guide/intro.md')->and($found['results'][2]['matches'])->toBe([]);

    // One file's budget is a share of the batch's, so many large files do not flood the context.
    $big = Workspace::for($project)->read('app/Greeter.php', 1, 200, 1500);
    expect(strlen($big['content']))->toBeLessThanOrEqual(1600);
});

test('each tool call in the pane carries a one-line result worked out from the whole result', function () {
    $project = Project::factory()->create();
    $context = workspaceContext($project);
    $user = User::factory()->create();
    $conversation = $context->factory->conversations()->create(['agent_id' => $context->agent->id, 'title' => 't']);

    $call = fn (string $name, array $args, array|string $result) => ['id' => 'x', 'name' => $name, 'arguments' => $args, 'result_id' => 'r', 'result' => is_array($result) ? json_encode($result) : $result];
    $steps = [['content' => '', 'tool_calls' => [
        $call('list_models', [], ['current' => ['provider' => 'lmstudio', 'model' => 'qwen'], 'providers' => [['models' => [1, 2, 3]], ['models' => [4]], ['model_count' => 40]]]),
        $call('get_settings', [], ['provider' => 'lmstudio', 'model' => 'qwen/qwen3.8-27b', 'reasoning' => 'high', 'context_window' => 32768, 'theme' => 'midnight', 'instructions' => str_repeat('long ', 200)]),
        $call('update_settings', ['reasoning' => 'low', 'model' => 'x'], ['updated' => ['reasoning', 'model'], 'settings' => []]),
        $call('list_pages', [], ['pages' => [['id' => 1], ['id' => 2], ['id' => 3]]]),
        $call('list_files', [], ['entries' => ['a/', 'b.php']]),
        $call('list_files', [], ['entries' => ['a/']]),
        $call('delete_page', ['ids' => [1, 2]], ['deleted' => 2, 'requested' => 2]),
        $call('read_file', ['path' => 'a.php'], ['snapshot' => 'commit abc', 'start_line' => 1, 'end_line' => 40, 'total_lines' => 300, 'content' => 'x']),
        $call('search_files', ['patterns' => ['a', 'b']], ['results' => [['matches' => [1, 2]], ['matches' => [3]]]]),
        $call('delete_page', ['id' => 99], ['error' => 'No such page in this factory.']),
        $call('mystery', [], ['alpha' => 'one', 'beta' => 2, 'gamma' => ['x'], 'delta' => 'four']),
        $call('plain', [], 'not json at all'),
    ]]];
    DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'participant_type' => User::class, 'participant_id' => $user->id, 'agent' => 'x', 'role' => 'assistant',
        'content' => 'done', 'attachments' => '[]', 'steps' => json_encode($steps), 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $tools = collect(FactoryController::conversationPayload($conversation->fresh())['messages'][0]['tools']);

    expect($tools->pluck('gist')->all())->toBe([
        '4 models listed, now lmstudio/qwen',
        'lmstudio/qwen/qwen3.8-27b · reasoning high · 32768 token window · midnight theme',
        'changed reasoning, model',
        '3 pages',
        '2 entries',
        '1 entry',
        'deleted 2 of 2',
        'lines 1-40 of 300',
        '3 matches',
        'No such page in this factory.',
        'alpha one · beta 2 · delta four',
        'not json at all',
    ]);
    expect($tools[9]['status'])->toBe('failed')->and($tools[2]['arguments'])->toBe(['reasoning' => 'low', 'model' => 'x']);
});
