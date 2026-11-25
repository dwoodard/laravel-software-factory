<?php

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\AgentRuntimes\RetriesTransientErrors;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\ProviderOverloadedException;

function retryFixture(): array
{
    ToolRegistry::sync();
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create();
    $conversation = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 't']);
    $user = User::factory()->create();

    // Each message is a second after the last, so ordering by time is not a tie on MySQL, whose timestamps have no fraction.
    $sent = 0;
    $message = function (string $content) use ($conversation, $user, &$sent) {
        DB::table('agent_conversation_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'participant_type' => User::class, 'participant_id' => $user->id, 'agent' => 'x',
            'role' => 'user', 'content' => $content, 'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => now()->addSeconds($sent), 'updated_at' => now()->addSeconds($sent++),
        ]);
    };
    $toolCall = fn (string $tool) => ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $agent->id, 'conversation_id' => $conversation->id, 'tool' => $tool, 'status' => 'completed']);

    return [$agent, $conversation, $message, $toolCall];
}

const PARSE_ERROR = 'HTTP request returned status code 500: Failed to parse tool call: Unexpected end of content.';

test('a turn that failed on an unreadable tool call is tried again and leaves no duplicate messages', function () {
    [$agent, $conversation, $message] = retryFixture();
    $message('earlier');
    $calls = 0;

    $result = (new RetriesTransientErrors)->run(function () use (&$calls, $message) {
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
        (new RetriesTransientErrors)->run(function () use (&$calls, $message, $inside) {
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
    expect($error)->toContain('Failed to parse tool call')->and($calls)->toBe(RetriesTransientErrors::ATTEMPTS);
});

test('a failed attempt that already changed something is not replayed, but one that only read is', function () {
    [$agent, $conversation, , $toolCall] = retryFixture();

    [$error, $calls] = failingTurn($agent, PARSE_ERROR, $conversation->id, fn () => $toolCall('create_work_item'));
    expect($error)->toContain('Failed to parse tool call')->and($calls)->toBe(1);

    $attempts = 0;
    $result = (new RetriesTransientErrors)->run(function () use (&$attempts, $toolCall) {
        if (++$attempts === 1) {
            $toolCall('read_file');
            throw new RuntimeException(PARSE_ERROR);
        }

        return 'ok';
    }, $agent, $conversation->id);
    expect($result)->toBe('ok')->and($attempts)->toBe(2);
});

test('an overloaded provider is retried after a short wait, but rate limits and other errors are not', function () {
    Sleep::fake();
    [$agent, $conversation] = retryFixture();

    $attempts = 0;
    $result = (new RetriesTransientErrors)->run(function () use (&$attempts) {
        if (++$attempts < 3) {
            throw ProviderOverloadedException::forProvider('gemini');
        }

        return 'answer';
    }, $agent, $conversation->id);
    expect($result)->toBe('answer')->and($attempts)->toBe(3);
    Sleep::assertSleptTimes(2);
    Sleep::assertSequence([Sleep::for(3)->seconds(), Sleep::for(6)->seconds()]);

    // Still failing after the last attempt: the error reaches the person.
    $calls = 0;
    expect(function () use ($agent, &$calls) {
        (new RetriesTransientErrors)->run(function () use (&$calls) {
            $calls++;
            throw ProviderOverloadedException::forProvider('gemini');
        }, $agent);
    })->toThrow(ProviderOverloadedException::class);
    expect($calls)->toBe(RetriesTransientErrors::ATTEMPTS);

    // A rate limit means the quota is used up, so waiting a few seconds would not help.
    [$error, $tries] = failingTurn($agent, 'Application rate limited by AI provider [groq].');
    expect($tries)->toBe(1);
});

test('a reply that is only a tool call written as text is tried again, and the error shows if it keeps happening', function () {
    [$agent, $conversation, $message] = retryFixture();
    $leak = 'to=functions.create_work_item?commentary <|constrain|>json<|message|>{"title":"tooltest item"}';
    $calls = 0;

    $result = (new RetriesTransientErrors)->run(function () use (&$calls, $message, $leak) {
        $message('hey');

        return ++$calls === 1 ? $leak : 'done';
    }, $agent, $conversation->id);

    expect($result)->toBe('done')->and($calls)->toBe(2)
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversation->id)->count())->toBe(1);

    // The server can cut the text off before the message marker.
    $calls = 0;
    expect((new RetriesTransientErrors)->run(function () use (&$calls) {
        return ++$calls === 1 ? 'to=functions.write_page?commentary?' : 'done';
    }, $agent))->toBe('done');

    $calls = 0;
    expect(function () use ($agent, &$calls, $leak) {
        (new RetriesTransientErrors)->run(function () use (&$calls, $leak) {
            $calls++;

            return $leak;
        }, $agent);
    })->toThrow(RuntimeException::class, 'wrote the call as text');
    expect($calls)->toBe(RetriesTransientErrors::ATTEMPTS);
});

test('after an unreadable tool call that follows a change, the agent is told what ran and carries on', function () {
    [$agent, $conversation, $message, $toolCall] = retryFixture();
    $notes = [];

    $result = (new RetriesTransientErrors)->run(function () use ($message, $toolCall) {
        $message('tell billing');
        $toolCall('write_page');
        throw new RuntimeException(PARSE_ERROR);
    }, $agent, $conversation->id, carryOn: function (string $note) use (&$notes) {
        $notes[] = $note;

        return 'carried on';
    });

    expect($result)->toBe('carried on')->and($notes)->toHaveCount(1)
        ->and($notes[0])->toContain('could not be read', '- write_page(', 'Do not make them again')
        // The failed try's message is removed, so the conversation holds the turn once.
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $conversation->id)->count())->toBe(0);
});

test('without a way to carry on, or for another kind of failure, a turn that changed something still fails', function () {
    [$agent, $conversation, , $toolCall] = retryFixture();
    $changeThenFail = fn (Throwable $e) => function () use ($toolCall, $e) {
        $toolCall('write_page');
        throw $e;
    };

    expect(fn () => (new RetriesTransientErrors)->run($changeThenFail(new RuntimeException(PARSE_ERROR)), $agent, $conversation->id))->toThrow(RuntimeException::class)
        ->and(fn () => (new RetriesTransientErrors)->run($changeThenFail(new RuntimeException('Connection refused')), $agent, $conversation->id, carryOn: fn () => 'no'))->toThrow(RuntimeException::class, 'Connection refused');
});
