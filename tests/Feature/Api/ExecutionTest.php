<?php

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\StepRun;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use App\Tools\Platform\WorkItems\CreateWorkItem;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Sanctum::actingAs(User::factory()->create(), ['*']));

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

        public function run(Agent $agent, string $input, ?StepRun $step = null): string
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

test('the tools a run called are listed on its step in the result', function () {
    ToolRegistry::sync();
    $factory = FactoryInstance::factory()->create();
    grant($factory->project);
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create();
    $agent->tools()->sync(ToolDefinition::query()->where('name', 'create_work_item')->pluck('id')->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create();

    app()->instance(LaravelAiRuntime::class, new class implements AgentRuntime
    {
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
            return '';
        }

        public function run(Agent $agent, string $input, ?StepRun $step = null): string
        {
            app(ToolExecutor::class)->execute(app(CreateWorkItem::class), new ToolContext($agent->factoryInstance, $agent, stepRun: $step), ['title' => 'Follow up']);

            return 'made one';
        }
    });

    $this->postJson("/api/v1/work-items/{$item->id}/execute")->assertStatus(202);
    $run = $item->runs()->firstOrFail();

    $calls = $this->getJson("/api/v1/workflow-runs/{$run->id}/result")->assertOk()->json('steps.0.tool_calls');
    expect($calls)->toHaveCount(1)->and($calls[0]['tool'])->toBe('create_work_item')->and($calls[0]['status'])->toBe('completed')
        ->and($calls[0]['output']['work_item']['title'])->toBe('Follow up');
});
