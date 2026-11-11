<?php

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Sanctum::actingAs(User::factory()->create()));

function fakeRuntime(?string $text, ?string $error = null): void
{
    app()->instance(LaravelAiRuntime::class, new class($text, $error) implements AgentRuntime
    {
        public function __construct(private ?string $text, private ?string $error) {}

        public function name(): string
        {
            return 'laravel-ai';
        }

        public function available(): bool
        {
            return true;
        }

        public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
        {
            return $this->run($agent, $message);
        }

        public function run(Agent $agent, string $input): string
        {
            return $this->error ? throw new RuntimeException($this->error) : $this->text.' <- '.$input;
        }
    });
}

test('executing a work item runs the agent and records the result', function () {
    fakeRuntime('done');
    $factory = FactoryInstance::factory()->create();
    grant($factory->project);
    Agent::factory()->for($factory, 'factoryInstance')->create();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create(['title' => 'Fix it', 'description' => 'now']);

    $this->postJson("/api/v1/work-items/{$item->id}/execute")->assertStatus(202);

    $run = $item->runs()->with('steps')->first();
    expect($run->status)->toBe('completed')
        ->and($run->steps->first()->output['text'])->toBe("done <- Fix it\n\nnow")
        ->and($item->refresh()->status)->toBe('completed');
});

test('a failing runtime marks step, run and work item failed', function () {
    fakeRuntime(null, 'boom');
    $factory = FactoryInstance::factory()->create();
    grant($factory->project);
    Agent::factory()->for($factory, 'factoryInstance')->create();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create();

    $this->postJson("/api/v1/work-items/{$item->id}/execute")->assertStatus(202);

    $run = $item->runs()->with('steps')->first();
    expect($run->status)->toBe('failed')
        ->and($run->steps->first()->error)->toBe('boom')
        ->and($item->refresh()->status)->toBe('failed');
});

test('execution needs an agent', function () {
    $item = WorkItem::factory()->create();
    grant($item->owningProject());

    $this->postJson("/api/v1/work-items/{$item->id}/execute")->assertUnprocessable();
});

test('agent controls and tools can be configured', function () {
    $agent = Agent::factory()->create();
    grant($agent->owningProject());
    $tool = ToolDefinition::factory()->create();

    $this->patchJson("/api/v1/agents/{$agent->id}", ['provider' => 'gemini', 'reasoning' => 'high', 'context' => ['history' => 'compact']])
        ->assertOk()->assertJsonPath('data.context.history', 'compact');

    $this->putJson("/api/v1/agents/{$agent->id}/tools", ['tools' => [['id' => $tool->id]]])->assertOk()->assertJsonCount(1, 'data');
    expect($agent->tools()->count())->toBe(1);
});
