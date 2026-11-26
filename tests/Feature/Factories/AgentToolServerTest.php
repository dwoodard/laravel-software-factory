<?php

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\AgentRuntimes\ClaudeCliRuntime;
use App\Services\AgentRuntimes\CodexCliRuntime;
use App\Services\AgentToolServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: User, 1: FactoryInstance, 2: Agent, 3: Agent} an owner, their factory, its lead on the Claude CLI, and a member */
function cliTeam(): array
{
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $lead = $factory->createDefaultAgent();
    $lead->update(['name' => 'Lead', 'runtime' => 'claude-cli', 'model' => 'haiku']);
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);

    return [$owner, $factory, $lead->fresh(), $member];
}

function rpc(string $token, string $method, array $params = [], int $id = 1): ?array
{
    return app(AgentToolServer::class)->handle($token, ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
}

test('a CLI agent is offered the factory tools switched on for it, and no others', function () {
    [$owner, $factory, $lead, $member] = cliTeam();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    $token = AgentToolServer::grant($lead, $conversation, $owner, null, 600);

    expect(rpc($token, 'initialize', ['protocolVersion' => '2025-06-18'])['result']['serverInfo']['name'])->toBe('software-factory')
        ->and(app(AgentToolServer::class)->handle($token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']))->toBeNull();

    $names = array_column(rpc($token, 'tools/list')['result']['tools'], 'name');
    // The lead's own tools, without the file readers a CLI has itself and without the coding tools nobody switched on.
    expect($names)->toContain('list_team', 'update_team_member', 'team_send', 'write_page')
        ->not->toContain('read_file', 'search_files', 'bash', 'write_file');

    $schema = collect(rpc($token, 'tools/list')['result']['tools'])->firstWhere('name', 'update_team_member')['inputSchema'];
    expect($schema['type'])->toBe('object')->and($schema['required'])->toBe(['member'])->and($schema['properties'])->toHaveKey('runtime')
        ->and($schema['properties']['enable_tools']['description'])->toContain('write_file', 'edit_file', 'bash');

    // A member's grant never offers the team tools, whatever it asks for.
    $mine = AgentToolServer::grant($member, null, $owner, null, 600);
    expect(array_column(rpc($mine, 'tools/list')['result']['tools'], 'name'))->not->toContain('update_team_member', 'add_team_member');
    $refused = rpc($mine, 'tools/call', ['name' => 'update_team_member', 'arguments' => ['member' => 'docs', 'lane' => 'Everything.']]);
    expect($refused['result']['isError'])->toBeTrue()->and($member->fresh()->lane)->toBe('Writes the docs.');

    // A tool switched off in Settings is gone from the next list and cannot be called.
    DB::table('factory_agent_tool')->where('agent_id', $lead->id)->whereIn('tool_id', DB::table('factory_tools')->where('name', 'write_page')->pluck('id'))->update(['enabled' => false]);
    expect(array_column(rpc($token, 'tools/list')['result']['tools'], 'name'))->not->toContain('write_page')
        ->and(rpc($token, 'tools/call', ['name' => 'write_page', 'arguments' => ['title' => 'x', 'html' => 'y']])['result']['isError'])->toBeTrue()
        ->and($factory->pages()->count())->toBe(0);
});

test('a CLI lead changes a member with its tool, and a runtime change waits for a person', function () {
    [$owner, $factory, $lead, $member] = cliTeam();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    $token = AgentToolServer::grant($lead, $conversation, $owner, null, 600);

    $changed = rpc($token, 'tools/call', ['name' => 'update_team_member', 'arguments' => ['member' => 'docs', 'lane' => 'Owns the API docs.', 'model' => 'small', 'reason' => 'Docs need a smaller model.']]);
    expect($changed['result']['isError'])->toBeFalse()->and($member->fresh()->lane)->toBe('Owns the API docs.')->and($member->fresh()->model)->toBe('small')
        ->and(ToolCall::query()->where('tool', 'update_team_member')->where('conversation_id', $conversation->id)->where('agent_id', $lead->id)->value('status'))->toBe('completed');

    // Switching how a member runs is asked of a person first, bound to that exact switch.
    $asked = json_decode(rpc($token, 'tools/call', ['name' => 'update_team_member', 'arguments' => ['member' => 'docs', 'runtime' => 'claude-cli', 'reason' => 'It needs the CLI.']])['result']['content'][0]['text'], true);
    expect($asked['approval_required'])->toBeTrue()->and($asked['summary'])->toContain('from laravel-ai to claude-cli')->and($member->fresh()->runtime)->toBe('laravel-ai');

    // Approving tells the conversation that asked, so the lead carries on by itself. Here its CLI only acknowledges.
    Process::fake(['*' => Process::result(json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'Noted.', 'session_id' => 'c-1', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]))]);
    FactoryOperations::for($factory)->decideApproval(Actor::human($owner), ApprovalRequest::query()->findOrFail($asked['approval_id']), true);
    Process::assertRan(fn ($process) => str_contains((string) $process->input, "I approved request {$asked['approval_id']}") && str_contains((string) $process->input, 'update_team_member with the same arguments'));
    expect(ApprovalRequest::query()->findOrFail($asked['approval_id'])->requested_action)->toMatchArray(['tool' => 'update_team_member', 'asked_by' => 'Lead', 'conversation' => $conversation->id]);
    rpc($token, 'tools/call', ['name' => 'update_team_member', 'arguments' => ['member' => 'docs', 'runtime' => 'claude-cli', 'reason' => 'It needs the CLI.']]);
    expect($member->fresh()->runtime)->toBe('claude-cli');

    // When the turn is over the grant is closed, and nothing more runs for it.
    AgentToolServer::revoke($token);
    expect(rpc($token, 'tools/list')['error']['message'])->toContain('This turn is over')
        ->and(rpc($token, 'tools/call', ['name' => 'update_team_member', 'arguments' => ['member' => 'docs', 'lane' => 'x']])['error']['code'])->toBe(-32001)
        ->and(rpc('made-up-token', 'tools/list')['error']['code'])->toBe(-32001);
});

test('the claude CLI is started with the tool server for an agent that has tools, in a file only its user can read, and Codex is not', function () {
    [$owner, $factory, $lead] = cliTeam();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    $seen = null;
    Process::fake(['*' => function ($process) use (&$seen) {
        $command = $process->command;
        $at = array_search('--mcp-config', $command, true);
        $path = $at === false ? null : $command[$at + 1];
        $seen = ['command' => $command, 'config' => $path ? json_decode((string) file_get_contents($path), true) : null, 'mode' => $path ? substr(sprintf('%o', fileperms($path)), -3) : null, 'path' => $path,
            'offered' => $path ? array_column(rpc(json_decode((string) file_get_contents($path), true)['mcpServers']['factory']['env']['FACTORY_AGENT_TOOLS_TOKEN'], 'tools/list')['result']['tools'], 'name') : []];

        return Process::result(json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'Done.', 'session_id' => 'c-1', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));
    }]);

    app(ClaudeCliRuntime::class)->reply($lead, $conversation->id, $owner, 'Who is on the team?');

    $server = $seen['config']['mcpServers']['factory'];
    expect($seen['command'])->toContain('--strict-mcp-config', '--allowedTools', 'mcp__factory')->and($seen['mode'])->toBe('600')
        ->and($server['args'])->toBe([base_path('artisan'), 'factory:mcp'])->and($seen['offered'])->toContain('team_send')
        // Neither the file nor the grant outlives the turn.
        ->and(file_exists($seen['path']))->toBeFalse()
        ->and(rpc($server['env']['FACTORY_AGENT_TOOLS_TOKEN'], 'tools/list')['error']['code'])->toBe(-32001);

    // The built-in tools stay the three that read.
    expect($seen['command'][array_search('--tools', $seen['command'], true) + 1])->toBe('Read,Grep,Glob');
    // A lead that can draft specs is told how, in the prompt the CLI starts with.
    expect($seen['command'][array_search('--append-system-prompt', $seen['command'], true) + 1])->toContain('## Writing a spec')->and($seen['offered'])->toContain('draft_spec');

    $lead->update(['runtime' => 'codex-cli', 'model' => null]);
    Process::fake(['*' => Process::result('{"type":"thread.started","thread_id":"t-1"}'."\n".'{"type":"item.completed","item":{"type":"agent_message","text":"Done."}}')]);
    app(CodexCliRuntime::class)->run($lead->fresh(), 'Hello');
    Process::assertRan(fn ($process) => ! in_array('--mcp-config', $process->command, true) && ! str_contains(implode(' ', $process->command), 'mcp'));
});
