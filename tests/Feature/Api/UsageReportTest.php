<?php

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Services\TraceReport;
use App\Services\UsageReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function reply(string $conversationId, array $usage, array $meta = [], string $role = 'assistant', ?DateTimeInterface $at = null): void
{
    DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::orderedUuid(), 'conversation_id' => $conversationId, 'agent' => 'x', 'role' => $role, 'content' => 'c', 'attachments' => '[]', 'steps' => '[]',
        'usage' => json_encode($usage), 'meta' => json_encode($meta), 'status' => 'completed', 'created_at' => $at ?? now(), 'updated_at' => $at ?? now(),
    ]);
}

test('usage is added up by provider and model, using what a reply recorded before the agent\'s current settings', function () {
    $factory = FactoryInstance::factory()->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['runtime' => 'laravel-ai', 'provider' => 'groq', 'model' => 'llama']);
    $c = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 't'])->id;

    reply($c, ['input_tokens' => 100, 'output_tokens' => 10], ['provider' => 'gemini', 'model' => 'flash']);
    reply($c, ['input_tokens' => 50, 'output_tokens' => 5, 'cache_read_input_tokens' => 40], ['provider' => 'gemini', 'model' => 'flash']);
    reply($c, ['input_tokens' => 7, 'output_tokens' => 1]);                                            // older reply: the agent's current settings
    reply($c, ['input_tokens' => 999], [], 'user');                                                      // not a reply
    reply($c, ['input_tokens' => 999, 'output_tokens' => 999], [], 'assistant', now()->subDays(10));    // outside the week

    $week = UsageReport::for($factory, 7);

    expect($week)->toBe([
        ['provider' => 'gemini', 'model' => 'flash', 'turns' => 2, 'input' => 150, 'cached' => 40, 'output' => 15],
        ['provider' => 'groq', 'model' => 'llama', 'turns' => 1, 'input' => 7, 'cached' => 0, 'output' => 1],
    ])->and(collect(UsageReport::for($factory, 30))->firstWhere('provider', 'groq')['turns'])->toBe(2)
        ->and(UsageReport::for(FactoryInstance::factory()->create(), 7))->toBe([]);
});

test('a trace lists the newest turns first, with the tools each one called and without their input or output', function () {
    $factory = FactoryInstance::factory()->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['runtime' => 'laravel-ai', 'provider' => 'groq', 'model' => 'llama']);
    $c = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 'Chat'])->id;
    $call = fn (string $tool, string $status, ?string $error = null, $at = null) => DB::table('factory_tool_calls')->insert([
        'factory_id' => $factory->id, 'agent_id' => $agent->id, 'conversation_id' => $c, 'tool' => $tool, 'status' => $status, 'input' => '{"secret":"x"}', 'output' => '{"big":"y"}',
        'error' => $error, 'duration_ms' => 12, 'created_at' => $at ?? now(),
    ]);

    reply($c, ['input_tokens' => 10, 'output_tokens' => 1], ['provider' => 'gemini', 'model' => 'flash'], 'assistant', now()->subMinutes(10));
    $call('list_pages', 'completed', null, now()->subMinutes(5));
    $call('write_page', 'failed', 'Boom', now()->subMinutes(5));
    reply($c, ['input_tokens' => 20, 'output_tokens' => 2]);

    $trace = TraceReport::for($factory);

    expect($trace)->toHaveCount(2)
        ->and($trace[0]['input'])->toBe(20)->and($trace[0]['provider'])->toBe('groq')
        ->and(array_column($trace[0]['tools'], 'tool'))->toBe(['list_pages', 'write_page'])
        ->and($trace[0]['tools'][1])->toMatchArray(['status' => 'failed', 'error' => 'Boom', 'ms' => 12])
        ->and($trace[1]['tools'])->toBe([])->and($trace[1]['provider'])->toBe('gemini')
        ->and(json_encode($trace))->not->toContain('secret')->not->toContain('big');
});
