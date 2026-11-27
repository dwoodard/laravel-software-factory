<?php

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\ApprovalRequired;
use App\Operations\FactoryOperations;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\AgentRuntimes\ClaudeCliRuntime;
use App\Services\AgentRuntimes\CodexCliRuntime;
use App\Services\Compaction;
use App\Support\Evidence;
use App\Support\MessagePresenter;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Laravel\Ai\Models\ConversationMessage;

function codexOutput(string $text, string $thread = 'thread-1'): string
{
    return implode("\n", [
        json_encode(['type' => 'thread.started', 'thread_id' => $thread]),
        json_encode(['type' => 'item.completed', 'item' => ['type' => 'error', 'message' => 'hook warning']]),
        json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'Looking.']]),
        json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => $text]]),
        json_encode(['type' => 'turn.completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 7]]),
    ]);
}

/** @return array{0: Agent, 1: Conversation, 2: User} */
function codexSetup(): array
{
    $user = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $user), 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['runtime' => 'codex-cli', 'model' => 'gpt-5-codex', 'instructions' => 'Be brief.']);
    $conversation = Conversation::query()->create(['factory_id' => $factory->id, 'agent_id' => $agent->id, 'title' => 'T', 'turn_status' => 'thinking']);

    return [$agent, $conversation, $user];
}

test('the registry knows the codex runtime', function () {
    expect(app(AgentRuntimeRegistry::class)->for('codex-cli'))->toBeInstanceOf(CodexCliRuntime::class);
});

test('a first turn runs read-only with the prompt on stdin, stores both messages and remembers the session', function () {
    [$agent, $conversation, $user] = codexSetup();
    Process::fake(['*' => Process::result(codexOutput('Four files.', 'sess-9'))]);

    $reply = app(CodexCliRuntime::class)->reply($agent, $conversation->id, $user, 'What is in app/?');

    expect($reply)->toBe('Four files.');
    Process::assertRan(function (PendingProcess $process) {
        $command = $process->command;

        return $command[1] === 'exec' && ! in_array('resume', $command, true)
            && in_array('sandbox_mode="read-only"', $command, true)
            && ! in_array('--dangerously-bypass-approvals-and-sandbox', $command, true)
            && in_array('--model', $command, true) && in_array('gpt-5-codex', $command, true)
            && end($command) === '-' && ! in_array('--ephemeral', $command, true)
            && str_starts_with($process->input, 'Be brief.') && str_contains($process->input, 'model dropdown') && str_ends_with($process->input, 'What is in app/?');
    });

    $messages = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('created_at')->orderBy('id')->get();
    expect($messages->pluck('role')->all())->toBe(['user', 'assistant'])
        ->and($messages[0]->content)->toBe('What is in app/?')->and($messages[0]->participant_id)->toBe($user->id)
        ->and($messages[1]->content)->toBe('Four files.')->and($messages[1]->usage['output_tokens'])->toBe(7);
    expect($conversation->fresh()->external_session_id)->toBe('codex-cli:sess-9');
});

test('a later turn resumes the saved session without repeating the instructions', function () {
    [$agent, $conversation, $user] = codexSetup();
    $conversation->update(['external_session_id' => 'codex-cli:sess-9']);
    Process::fake(['*' => Process::result(codexOutput('Yes.', 'sess-9'))]);

    app(CodexCliRuntime::class)->reply($agent, $conversation->id, $user, 'And tests/?');

    Process::assertRan(function (PendingProcess $process) {
        $command = $process->command;

        return $command[2] === 'resume' && in_array('sess-9', $command, true) && end($command) === '-' && $process->input === 'And tests/?';
    });
});

test('attached pictures are passed to codex and kept in the stored message', function () {
    [$agent, $conversation, $user] = codexSetup();
    Process::fake(['*' => Process::result(codexOutput('A red pixel.'))]);

    app(CodexCliRuntime::class)->reply($agent, $conversation->id, $user, 'What is this?', ["factory/images/{$agent->factory_id}/a.png"]);

    Process::assertRan(fn (PendingProcess $process) => in_array('--image', $process->command, true));
    $user = ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', 'user')->first();
    expect($user->attachments[0])->toBe(['type' => 'local-image', 'path' => "factory/images/{$agent->factory_id}/a.png"]);
});

test('a picture sent to a CLI agent shows in the conversation, and a path into another factory\'s folder does not', function () {
    [$agent, $conversation, $user] = codexSetup();
    Process::fake(['*' => Process::result(codexOutput('A red pixel.'))]);
    $mine = "factory/images/{$agent->factory_id}/0b5e1c2a-1111-4222-8333-444455556666.png";
    $other = 'factory/images/'.($agent->factory_id + 1).'/0b5e1c2a-1111-4222-8333-444455556677.png';

    app(CodexCliRuntime::class)->reply($agent, $conversation->id, $user, 'What is this?', [$mine, $other]);

    $stored = ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', 'user')->firstOrFail();
    $images = (new MessagePresenter($conversation->refresh()))->present($stored, [])['images'];
    expect($images)->toHaveCount(1)->and($images[0]['name'])->toBe(basename($mine))
        ->and($images[0]['url'])->toContain(basename($mine));
});

test('a failed turn throws and leaves no messages behind', function () {
    [$agent, $conversation, $user] = codexSetup();
    Process::fake(['*' => Process::result(json_encode(['type' => 'turn.failed', 'error' => ['message' => 'not signed in']]), 'boom', 1)]);

    expect(fn () => app(CodexCliRuntime::class)->reply($agent, $conversation->id, $user, 'hi'))->toThrow(RuntimeException::class, 'not signed in');
    expect(ConversationMessage::query()->where('conversation_id', $conversation->id)->count())->toBe(0)
        ->and($conversation->fresh()->external_session_id)->toBeNull();
});

test('a single run does not save a session', function () {
    [$agent] = codexSetup();
    Process::fake(['*' => Process::result(codexOutput('Done.'))]);

    expect(app(CodexCliRuntime::class)->run($agent, 'Summarise'))->toBe('Done.');
    Process::assertRan(fn (PendingProcess $process) => in_array('--ephemeral', $process->command, true));
});

test('codex counts as unavailable when it is not signed in', function () {
    Process::fake(['*' => Process::result('', 'Not logged in', 1)]);
    expect(app(CodexCliRuntime::class)->available())->toBeFalse();

    Process::fake(['*' => Process::result('Logged in using ChatGPT')]);
    expect(app(CodexCliRuntime::class)->available())->toBeTrue();
});

/** @return array<int, array<string, mixed>> */
function claudeOutput(string $text, string $session = 'c-1'): string
{
    return json_encode([
        ['type' => 'system', 'subtype' => 'init', 'tools' => ['Read', 'Grep', 'Glob']],
        ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => $text, 'session_id' => $session, 'usage' => ['input_tokens' => 50, 'output_tokens' => 3, 'service_tier' => 'standard']],
    ]);
}

test('the registry knows the claude runtime', function () {
    expect(app(AgentRuntimeRegistry::class)->for('claude-cli'))->toBeInstanceOf(ClaudeCliRuntime::class);
});

test('a claude turn is limited to read tools, takes the prompt on stdin and stores both messages', function () {
    [$agent, $conversation, $user] = codexSetup();
    $agent->update(['runtime' => 'claude-cli', 'model' => 'claude-sonnet-5-5']);
    Process::fake(['*' => Process::result(claudeOutput('Four files.', 'c-9'))]);

    $reply = app(ClaudeCliRuntime::class)->reply($agent->fresh(), $conversation->id, $user, 'What is in app/?');

    expect($reply)->toBe('Four files.');
    Process::assertRan(function (PendingProcess $process) {
        $c = $process->command;
        $at = fn (string $flag) => $c[array_search($flag, $c, true) + 1] ?? null;

        return $c[1] === '-p' && $at('--tools') === 'Read,Grep,Glob' && $at('--permission-mode') === 'dontAsk'
            && in_array('--strict-mcp-config', $c, true) && $at('--setting-sources') === ''
            && $at('--model') === 'claude-sonnet-5-5' && str_starts_with($at('--append-system-prompt'), 'Be brief.') && str_contains($at('--append-system-prompt'), 'model dropdown')
            && ! in_array('--resume', $c, true) && ! in_array('--dangerously-skip-permissions', $c, true)
            && $process->input === 'What is in app/?';
    });
    expect(ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('created_at')->orderBy('id')->pluck('role')->all())->toBe(['user', 'assistant'])
        ->and($conversation->fresh()->external_session_id)->toBe('claude-cli:c-9');
});

test('a later claude turn resumes the saved session', function () {
    [$agent, $conversation, $user] = codexSetup();
    $conversation->update(['external_session_id' => 'claude-cli:c-9']);
    Process::fake(['*' => Process::result(claudeOutput('Yes.', 'c-9'))]);

    app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'And tests/?');

    Process::assertRan(fn (PendingProcess $process) => ($process->command[array_search('--resume', $process->command, true) + 1] ?? null) === 'c-9');
});

test('a claude error result throws and leaves no messages', function () {
    [$agent, $conversation, $user] = codexSetup();
    Process::fake(['*' => Process::result(json_encode([['type' => 'result', 'is_error' => true, 'result' => 'Not logged in']]), '', 1)]);

    expect(fn () => app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'hi'))->toThrow(RuntimeException::class, 'Not logged in');
    expect(ConversationMessage::query()->where('conversation_id', $conversation->id)->count())->toBe(0);
});

test('a single claude run does not keep a session', function () {
    [$agent] = codexSetup();
    Process::fake(['*' => Process::result(claudeOutput('Done.'))]);

    expect(app(ClaudeCliRuntime::class)->run($agent, 'Summarise'))->toBe('Done.');
    Process::assertRan(fn (PendingProcess $process) => in_array('--no-session-persistence', $process->command, true));
});

test('an owner can switch the agent to a cli runtime, and an unknown or non-owner change is refused', function () {
    [$agent, , $owner] = codexSetup();
    $factory = $agent->factoryInstance;

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['runtime' => 'claude-cli', 'model' => ''])->assertSessionHasNoErrors();
    expect($agent->fresh()->runtime)->toBe('claude-cli');
    expect($factory->events()->where('kind', 'settings.updated')->where('summary', 'like', '%runtime%')->exists())->toBeTrue();

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['runtime' => 'pi-durable'])->assertSessionHasErrors('runtime');
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $this->actingAs($member)->patch("/factories/{$factory->uuid}/agent", ['runtime' => 'laravel-ai'])->assertForbidden();
    expect($agent->fresh()->runtime)->toBe('claude-cli');
});

test('an agent needs a person to approve a runtime switch, and the approval works once', function () {
    [$agent, , $owner] = codexSetup();
    $ops = FactoryOperations::for($agent->factoryInstance);
    $asAgent = Actor::agent($agent);

    // Nothing else in the same call changes while the switch waits.
    expect(fn () => $ops->agentSettingsUpdate($asAgent, $agent, ['runtime' => 'claude-cli', 'name' => 'Renamed', 'reason' => 'Use the CLI.']))->toThrow(ApprovalRequired::class);
    expect($agent->fresh()->runtime)->toBe('codex-cli')->and($agent->fresh()->name)->not->toBe('Renamed');

    $approval = ApprovalRequest::query()->where('factory_id', $agent->factory_id)->where('status', 'pending')->firstOrFail();
    $ops->decideApproval(Actor::human($owner), $approval, true);

    $ops->agentSettingsUpdate($asAgent, $agent, ['runtime' => 'claude-cli', 'name' => 'Renamed', 'reason' => 'Use the CLI.']);
    expect($agent->fresh()->runtime)->toBe('claude-cli')->and($agent->fresh()->name)->toBe('Renamed');

    // The approval was for one switch. Another needs a new one.
    expect(fn () => $ops->agentSettingsUpdate($asAgent, $agent->fresh(), ['runtime' => 'codex-cli', 'reason' => 'Back to Codex.']))->toThrow(ApprovalRequired::class);
});

test('a person switches the runtime without approval, and a no-op switch asks for nothing', function () {
    [$agent, , $owner] = codexSetup();
    $ops = FactoryOperations::for($agent->factoryInstance);

    $ops->agentSettingsUpdate(Actor::human($owner), $agent, ['runtime' => 'claude-cli']);
    expect($agent->fresh()->runtime)->toBe('claude-cli');

    $ops->agentSettingsUpdate(Actor::agent($agent->fresh()), $agent->fresh(), ['runtime' => 'claude-cli']);
    expect(ApprovalRequest::query()->count())->toBe(0);
});

test('a session saved by another runtime is not resumed', function () {
    [$agent, $conversation, $user] = codexSetup();
    $conversation->update(['external_session_id' => 'codex-cli:sess-9']);
    Process::fake(['*' => Process::result(claudeOutput('Fresh.', 'c-2'))]);

    app(ClaudeCliRuntime::class)->reply($agent, $conversation->id, $user, 'Continue');

    Process::assertRan(fn (PendingProcess $process) => ! in_array('--resume', $process->command, true));
    expect($conversation->fresh()->external_session_id)->toBe('claude-cli:c-2');
});

test('switching runtime clears the old model unless a new one is given', function () {
    [$agent, , $owner] = codexSetup();
    $agent->update(['runtime' => 'laravel-ai', 'model' => 'openai/gpt-oss-20b']);
    $ops = FactoryOperations::for($agent->factoryInstance);
    $person = Actor::human($owner);

    $ops->agentSettingsUpdate($person, $agent, ['runtime' => 'codex-cli', 'model' => '']);
    expect($agent->fresh()->runtime)->toBe('codex-cli')->and($agent->fresh()->model)->toBeNull();

    $ops->agentSettingsUpdate($person, $agent->fresh(), ['runtime' => 'claude-cli', 'model' => 'claude-sonnet-5-5']);
    expect($agent->fresh()->model)->toBe('claude-sonnet-5-5');

    $ops->agentSettingsUpdate($person, $agent->fresh(), ['name' => 'Same runtime']);
    expect($agent->fresh()->model)->toBe('claude-sonnet-5-5');
});

test('the runtime status says whether the cli is signed in and how to sign in', function () {
    [$agent, , $owner] = codexSetup();
    $url = "/factories/{$agent->factoryInstance->uuid}/runtime-status";

    Process::fake(['*' => Process::result('', 'Not logged in', 1)]);
    $this->actingAs($owner)->getJson("{$url}?runtime=codex-cli")->assertOk()->assertJson(['signed_in' => false, 'command' => 'codex login']);

    // Kept for a short while, so the settings popup does not run the CLI on every open. Asking again bypasses it.
    Process::fake(['*' => Process::result('ok')]);
    $this->actingAs($owner)->getJson("{$url}?runtime=codex-cli")->assertJson(['signed_in' => false]);
    $this->actingAs($owner)->getJson("{$url}?runtime=codex-cli&refresh=1")->assertJson(['signed_in' => true]);
    $this->actingAs($owner)->getJson("{$url}?runtime=claude-cli")->assertJson(['signed_in' => true, 'command' => 'claude auth login']);

    $this->actingAs($owner)->getJson("{$url}?runtime=laravel-ai")->assertStatus(422);
    $this->actingAs(User::factory()->create())->getJson("{$url}?runtime=codex-cli")->assertNotFound();
});

test('a bare cli name is found in ~/.local/bin even when the web server PATH does not include it', function () {
    $home = sys_get_temp_dir().'/factory-home-'.uniqid();
    mkdir("{$home}/.local/bin", 0777, true);
    file_put_contents("{$home}/.local/bin/codex", "#!/bin/sh\n");
    chmod("{$home}/.local/bin/codex", 0755);
    $oldHome = getenv('HOME');
    $oldPath = getenv('PATH');
    putenv("HOME={$home}");
    putenv('PATH=/usr/bin:/bin');
    Process::fake(['*' => Process::result('Logged in')]);

    try {
        expect(app(CodexCliRuntime::class)->available())->toBeTrue();
        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === "{$home}/.local/bin/codex" && str_contains($process->environment['PATH'], "{$home}/.local/bin"));
    } finally {
        putenv("HOME={$oldHome}");
        putenv("PATH={$oldPath}");
        @unlink("{$home}/.local/bin/codex");
    }
});

test('the agent pane shows the model that answers, and never the factory default for a cli runtime', function () {
    config(['factory.default_provider' => 'lmstudio', 'factory.default_model' => 'openai/gpt-oss-20b']);
    [$agent, , $owner] = codexSetup();
    $url = "/factories/{$agent->factoryInstance->uuid}";

    $agent->update(['runtime' => 'codex-cli', 'model' => null]);
    $this->actingAs($owner)->get($url)->assertInertia(fn ($page) => $page->where('agent.runtime', 'codex-cli')->where('agent.provider', null)->where('agent.model', null)->where('agent.vision', null));

    $agent->update(['model' => 'gpt-5-codex']);
    $this->actingAs($owner)->get($url)->assertInertia(fn ($page) => $page->where('agent.model', 'gpt-5-codex'));

    $agent->update(['runtime' => 'laravel-ai', 'provider' => null, 'model' => null]);
    $this->actingAs($owner)->get($url)->assertInertia(fn ($page) => $page->where('agent.provider', 'lmstudio')->where('agent.model', 'openai/gpt-oss-20b'));
});

test('the model picker offers the models of the chosen cli, not the factory defaults', function () {
    [$agent, , $owner] = codexSetup();
    $url = "/factories/{$agent->factoryInstance->uuid}/runtime-status";
    Cache::forget('factory.codex-models');
    Process::fake(['*models*' => Process::result(json_encode(['models' => [
        ['slug' => 'gpt-5.6-terra', 'display_name' => 'GPT-5.6-Terra', 'visibility' => 'list', 'priority' => 8],
        ['slug' => 'gpt-5.6-sol', 'display_name' => 'GPT-5.6-Sol', 'visibility' => 'list', 'priority' => 6],
        ['slug' => 'codex-auto-review', 'display_name' => 'Codex Auto Review', 'visibility' => 'hide', 'priority' => 43],
        ['slug' => 'kimi-k3:cloud', 'display_name' => 'kimi-k3:cloud', 'visibility' => 'list', 'priority' => -3],
    ]])), '*' => Process::result('ok')]);

    $this->actingAs($owner)->getJson("{$url}?runtime=codex-cli")->assertOk()
        ->assertExactJson(['runtime' => 'codex-cli', 'signed_in' => true, 'command' => 'codex login', 'models' => [
            ['id' => 'gpt-5.6-sol', 'label' => 'GPT-5.6-Sol'], ['id' => 'gpt-5.6-terra', 'label' => 'GPT-5.6-Terra'],
        ]]);

    $claude = $this->actingAs($owner)->getJson("{$url}?runtime=claude-cli")->json('models');
    expect(array_column($claude, 'id'))->toBe(['fable', 'opus', 'sonnet', 'haiku']);
});

/** A Claude turn as it streams: one event a line, its own reads with their results, then the answer. */
function claudeStream(string $text, array $reads): string
{
    $lines = [['type' => 'system', 'subtype' => 'init', 'tools' => ['Read', 'Grep', 'Glob']]];
    foreach ($reads as $i => [$name, $input, $failed]) {
        $lines[] = ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => "t{$i}", 'name' => $name, 'input' => $input]]]];
        $lines[] = ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => "t{$i}", 'is_error' => $failed, 'content' => 'x']]]];
    }
    $lines[] = ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => $text, 'session_id' => 'c-1', 'usage' => ['input_tokens' => 5, 'output_tokens' => 1]];

    return implode("\n", array_map('json_encode', $lines))."\n";
}

test('a claude agent\'s own reads go on the record, so its work line shows what it read', function () {
    [$agent, $conversation, $user] = codexSetup();
    $agent->update(['runtime' => 'claude-cli']);
    $dir = storage_path('app/factory/cli-empty');
    Process::fake(['*' => Process::result(claudeStream('It is in User.php.', [
        ['Read', ['file_path' => "{$dir}/app/Models/User.php", 'offset' => 10], false],
        ['Grep', ['pattern' => 'class User', 'path' => "{$dir}/app"], false],
        ['Glob', ['pattern' => '**/*.php'], true],
        ['Read', ['file_path' => '/etc/hosts'], false],
    ]))]);

    expect(app(ClaudeCliRuntime::class)->reply($agent->fresh(), $conversation->id, $user, 'Where is the user model?'))->toBe('It is in User.php.');
    Process::assertRan(fn (PendingProcess $p) => $p->command[array_search('--output-format', $p->command, true) + 1] === 'stream-json' && in_array('--verbose', $p->command, true));

    $calls = ToolCall::query()->where('conversation_id', $conversation->id)->orderBy('id')->get();
    expect($calls->pluck('tool')->all())->toBe(['cli_read', 'cli_grep', 'cli_glob', 'cli_read'])
        ->and($calls[0]->input)->toHaveCount(2)->and($calls[0]->input['path'])->toBe('app/Models/User.php')->and($calls[0]->input['start_line'])->toBe(10)
        ->and($calls[1]->input)->toHaveCount(2)->and($calls[1]->input['pattern'])->toBe('class User')->and($calls[1]->input['path'])->toBe('app')
        ->and($calls[2]->status)->toBe('failed')
        // A path outside the folder it works in is kept by its name only.
        ->and($calls[3]->input)->toBe(['path' => 'outside the project: hosts'])
        ->and(Evidence::work($conversation->fresh()))->toContain('cli_read 2')->toContain('Files read: app/Models/User.php')->not->toContain('unchecked');
});

test('a read seen as it streamed and again in the whole output is recorded once, and nothing is recorded outside a turn', function () {
    [$agent, $conversation, $user] = codexSetup();
    $runtime = app(ClaudeCliRuntime::class);
    $stream = claudeStream('Done.', [['Read', ['file_path' => storage_path('app/factory/cli-empty/a.txt')], false]]);
    $call = fn (string $method, ...$args) => (new ReflectionMethod($runtime, $method))->invoke($runtime, ...$args);
    (new ReflectionProperty($runtime, 'turn'))->setValue($runtime, ['agent' => $agent, 'conversation' => $conversation, 'user' => $user, 'step' => null, 'directory' => storage_path('app/factory/cli-empty')]);

    $call('beforeOutput');
    foreach (str_split($stream, 37) as $chunk) {
        $call('onOutput', $chunk);
    }
    $call('afterOutput', $stream);
    expect(ToolCall::query()->where('conversation_id', $conversation->id)->count())->toBe(1);

    (new ReflectionProperty($runtime, 'turn'))->setValue($runtime, null);
    $call('afterOutput', claudeStream('Done.', [['Read', ['file_path' => '/tmp/b.txt'], false]]));
    expect(ToolCall::query()->count())->toBe(1);
});

test('a CLI agent is compacted: its CLI writes the summary, and its next turn starts a fresh session given it', function () {
    [$agent, $conversation, $user] = codexSetup();
    $agent->update(['runtime' => 'claude-cli', 'model' => 'sonnet']);
    $runtime = app(ClaudeCliRuntime::class);
    Process::fake(['*' => Process::sequence()
        ->push(Process::result(claudeOutput('Friday.', 'c-9')))
        ->push(Process::result(claudeOutput('From main.', 'c-9')))
        ->push(Process::result(claudeOutput('SUMMARY: release on Friday, from main.', 'w-1')))
        ->push(Process::result(claudeOutput('Friday, as agreed.', 'c-10')))]);
    $runtime->reply($agent->fresh(), $conversation->id, $user, 'When do we release?');
    $runtime->reply($agent->fresh(), $conversation->id, $user, 'From which branch?');
    expect($conversation->fresh()->external_session_id)->toBe('claude-cli:c-9');

    $conversation->update(['turn_status' => 'idle']);
    expect(FactoryOperations::for($agent->factoryInstance)->conversationCompact(Actor::human($user), $conversation->fresh()))->toBeTrue();
    $compacted = $conversation->fresh();
    expect($compacted->summary)->toBe('SUMMARY: release on Friday, from main.')->and($compacted->external_session_id)->toBeNull()
        ->and(Compaction::settings($agent->fresh())['window'])->toBe(200000);

    $runtime->reply($agent->fresh(), $conversation->id, $user, 'Remind me of the day.');
    Process::assertRan(fn (PendingProcess $p) => ! in_array('--resume', $p->command, true)
        && str_contains((string) $p->input, 'This conversation was compacted') && str_contains((string) $p->input, 'SUMMARY: release on Friday')
        && str_contains((string) $p->input, 'From which branch?') && str_ends_with((string) $p->input, 'Remind me of the day.'));
    expect(ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', 'user')->orderByDesc('created_at')->orderByDesc('id')->value('content'))->toBe('Remind me of the day.')
        ->and($conversation->fresh()->external_session_id)->toBe('claude-cli:c-10');
});
