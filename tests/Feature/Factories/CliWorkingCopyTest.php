<?php

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Services\AgentRuntimes\ClaudeCliRuntime;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config([
        'factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid(),
        'factory.claude.binary' => '/opt/fake/claude',
    ]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

function copyCliResult(string $text, string $session = 's-1'): string
{
    return (string) json_encode([['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => $text, 'session_id' => $session, 'usage' => []]]);
}

/**
 * A claude-cli agent in a factory whose project has a snapshot, in a conversation.
 *
 * @param  list<string>  $tools
 * @return array{0: Agent, 1: Conversation, 2: User}
 */
function copyCliAgent(array $tools): array
{
    $user = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $user), 'project')->create();
    Workspace::for($factory->project)->sync(sourceRepo('cli-copy'));
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['runtime' => 'claude-cli', 'model' => null]);
    ToolRegistry::sync();
    foreach ($tools as $name) {
        $agent->tools()->attach(ToolDefinition::query()->where('name', $name)->value('id'), ['enabled' => true]);
    }
    $conversation = Conversation::query()->create(['factory_id' => $factory->id, 'agent_id' => $agent->id, 'title' => 'T', 'turn_status' => 'thinking']);

    return [$agent, $conversation, $user];
}

test('a claude agent that can change code starts its conversation turn in the factory copy, made before the turn', function () {
    [$agent, $conversation, $user] = copyCliAgent(['write_file']);
    Process::fake(["'/opt/fake/claude' *" => Process::result(copyCliResult('Done.'))]);

    app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'Add a file');

    $copy = WorkingCopy::for($agent->factoryInstance);
    expect($copy->exists())->toBeTrue();
    Process::assertRan(fn (PendingProcess $process) => $process->command[0] === '/opt/fake/claude' && $process->path === $copy->root);
});

test('a claude agent without coding tools reads the factory copy once there is one, and the snapshot before that', function () {
    [$agent, $conversation, $user] = copyCliAgent([]);
    Process::fake(["'/opt/fake/claude' *" => Process::result(copyCliResult('Read.'))]);

    app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'What is here?');
    $copy = WorkingCopy::for($agent->factoryInstance);
    expect($copy->exists())->toBeFalse();
    Process::assertRan(fn (PendingProcess $process) => $process->command[0] === '/opt/fake/claude' && $process->path === Workspace::for($agent->factoryInstance->project)->root);

    $copy->write('notes/new.md', "written by a teammate\n");
    app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'And now?');
    Process::assertRan(fn (PendingProcess $process) => $process->command[0] === '/opt/fake/claude' && $process->path === $copy->root);
});

test('a session the cli cannot find in its new folder is started again, and any other failure is not retried', function () {
    [$agent, $conversation, $user] = copyCliAgent(['write_file']);
    $conversation->update(['external_session_id' => 'claude-cli:old']);
    Process::fake(["'/opt/fake/claude' *" => Process::sequence()
        ->push(Process::result('', 'No conversation found with session ID: old', 1))
        ->push(Process::result(copyCliResult('Fresh.', 'new')))]);

    expect(app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'Carry on'))->toBe('Fresh.')
        ->and($conversation->fresh()->external_session_id)->toBe('claude-cli:new');
    Process::assertRanTimes(fn (PendingProcess $process) => $process->command[0] === '/opt/fake/claude', 2);
    Process::assertRan(fn (PendingProcess $process) => $process->command[0] === '/opt/fake/claude' && ! in_array('--resume', $process->command, true));

    // Any other failure on a resumed turn is reported, not retried.
    $conversation->update(['external_session_id' => 'claude-cli:new']);
    Process::fake(["'/opt/fake/claude' *" => Process::result(copyCliResult(''), 'Not logged in', 1)]);
    expect(fn () => app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'Again'))->toThrow(RuntimeException::class);
    // Two calls before this one, and this one only once.
    Process::assertRanTimes(fn (PendingProcess $process) => $process->command[0] === '/opt/fake/claude', 3);
});
