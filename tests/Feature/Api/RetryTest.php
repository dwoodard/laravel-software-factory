<?php

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\AgentRuntimes\RetriesToolParseErrors;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function retryFixture(): array
{
    ToolRegistry::sync();
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create();
    $conversation = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 't']);
    $user = User::factory()->create();

    $message = fn (string $content) => DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'participant_type' => User::class, 'participant_id' => $user->id, 'agent' => 'x',
        'role' => 'user', 'content' => $content, 'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $toolCall = fn (string $tool) => ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $agent->id, 'conversation_id' => $conversation->id, 'tool' => $tool, 'status' => 'completed']);

    return [$agent, $conversation, $message, $toolCall];
}

const PARSE_ERROR = 'HTTP request returned status code 500: Failed to parse tool call: Unexpected end of content.';

test('a turn that failed on an unreadable tool call is tried again and leaves no duplicate messages', function () {
    [$agent, $conversation, $message] = retryFixture();
    $message('earlier');
    $calls = 0;

    $result = (new RetriesToolParseErrors)->run(function () use (&$calls, $message) {
        $message('hey');
        if (++$calls === 1) {
            throw new RuntimeException(PARSE_ERROR);
        }

        return 'answer';
    }, $agent, $conversation->id);

    expect($result)->toBe('answer')->and($calls)->toBe(2)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversation->id)->orderBy('created_at')->pluck('content')->all())->toBe(['earlier', 'hey']);
});

/** Runs a turn that always fails with $message, returning the exception and how many attempts were made. */
function failingTurn(Agent $agent, string $message, ?string $conversationId = null, ?Closure $inside = null): array
{
    $calls = 0;

    try {
        (new RetriesToolParseErrors)->run(function () use (&$calls, $message, $inside) {
            $calls++;
            $inside && $inside();
            throw new RuntimeException($message);
        }, $agent, $conversationId);
    } catch (RuntimeException $e) {
        return [$e->getMessage(), $calls];
    }

    return [null, $calls];
}

test('other errors are not retried, and retries stop after three attempts', function () {
    [$agent] = retryFixture();

    [$error, $calls] = failingTurn($agent, 'Could not connect to AI provider [lmstudio].');
    expect($error)->toContain('Could not connect')->and($calls)->toBe(1);

    [$error, $calls] = failingTurn($agent, PARSE_ERROR);
    expect($error)->toContain('Failed to parse tool call')->and($calls)->toBe(RetriesToolParseErrors::ATTEMPTS);
});

test('a failed attempt that already changed something is not replayed, but one that only read is', function () {
    [$agent, $conversation, , $toolCall] = retryFixture();

    [$error, $calls] = failingTurn($agent, PARSE_ERROR, $conversation->id, fn () => $toolCall('create_work_item'));
    expect($error)->toContain('Failed to parse tool call')->and($calls)->toBe(1);

    $attempts = 0;
    $result = (new RetriesToolParseErrors)->run(function () use (&$attempts, $toolCall) {
        if (++$attempts === 1) {
            $toolCall('read_file');
            throw new RuntimeException(PARSE_ERROR);
        }

        return 'ok';
    }, $agent, $conversation->id);
    expect($result)->toBe('ok')->and($attempts)->toBe(2);
});
