<?php

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\SubagentRun;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

function subagentFactory(array $agentTools = ['read_page', 'list_work_items']): array
{
    ToolRegistry::sync();
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['name' => 'Ada']);
    $agent->tools()->sync(ToolDefinition::query()->whereIn('name', $agentTools)->pluck('id')->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());

    return [$factory, $agent];
}

test('a person can spawn a subagent run, which starts pending and is recorded', function () {
    [$factory] = subagentFactory();
    $me = User::factory()->create();

    $run = FactoryOperations::for($factory)->subagentSpawn(Actor::human($me), ['prompt' => 'Summarize the server', 'tools' => ['read_page']]);

    expect($run->status)->toBe('pending')->and($run->tools)->toBe(['read_page'])->and($run->parent_agent_id)->toBeNull()
        ->and($run->spawned_by)->toBe($me->name)->and($run->started_at)->toBeNull()
        ->and($factory->events()->where('kind', 'subagent.spawned')->count())->toBe(1);
});

test('limits are clamped to the configured ceilings and cannot be raised', function () {
    [$factory] = subagentFactory();
    config(['factory.subagents.max_tool_calls' => 8, 'factory.subagents.timeout_seconds' => 300, 'factory.subagents.max_concurrent' => 10]);
    $ops = FactoryOperations::for($factory);

    $big = $ops->subagentSpawn(Actor::system(), ['prompt' => 'a', 'tools' => ['read_page'], 'max_tool_calls' => 500, 'timeout_seconds' => 9999]);
    $small = $ops->subagentSpawn(Actor::system(), ['prompt' => 'b', 'tools' => ['read_page'], 'max_tool_calls' => 3, 'timeout_seconds' => 60]);
    $default = $ops->subagentSpawn(Actor::system(), ['prompt' => 'c', 'tools' => ['read_page']]);

    expect([$big->max_tool_calls, $big->timeout_seconds])->toBe([8, 300])
        ->and([$small->max_tool_calls, $small->timeout_seconds])->toBe([3, 60])
        ->and([$default->max_tool_calls, $default->timeout_seconds])->toBe([8, 300]);
});

test('an agent can only hand down tools it has itself', function () {
    [$factory, $agent] = subagentFactory(['read_page']);
    $ops = FactoryOperations::for($factory);

    $ok = $ops->subagentSpawn(Actor::agent($agent), ['prompt' => 'x', 'tools' => ['read_page']]);
    expect($ok->parent_agent_id)->toBe($agent->id)->and($ok->spawned_by)->toBe('agent:Ada');

    expect(fn () => $ops->subagentSpawn(Actor::agent($agent), ['prompt' => 'x', 'tools' => ['read_page', 'write_page']]))
        ->toThrow(OperationException::class, 'write_page');
});

test('a tool the agent has revoked or that is unapproved cannot be handed down', function () {
    [$factory, $agent] = subagentFactory(['read_page', 'list_work_items']);
    $agent->tools()->updateExistingPivot(ToolDefinition::where('name', 'read_page')->value('id'), ['enabled' => false]);
    ToolDefinition::where('name', 'list_work_items')->update(['approved' => false]);

    expect(fn () => FactoryOperations::for($factory)->subagentSpawn(Actor::agent($agent), ['prompt' => 'x', 'tools' => ['read_page']]))->toThrow(OperationException::class)
        ->and(fn () => FactoryOperations::for($factory)->subagentSpawn(Actor::agent($agent), ['prompt' => 'x', 'tools' => ['list_work_items']]))->toThrow(OperationException::class);
});

test('a subagent can never be given the ability to spawn subagents', function () {
    [$factory] = subagentFactory();

    expect(fn () => FactoryOperations::for($factory)->subagentSpawn(Actor::system(), ['prompt' => 'x', 'tools' => ['delegate_task']]))
        ->toThrow(OperationException::class, 'cannot spawn');
});

test('no more than the configured number of subagents can be active at once, and finished ones free a slot', function () {
    [$factory] = subagentFactory();
    config(['factory.subagents.max_concurrent' => 2]);
    $ops = FactoryOperations::for($factory);

    $first = $ops->subagentSpawn(Actor::system(), ['prompt' => '1', 'tools' => ['read_page']]);
    $ops->subagentSpawn(Actor::system(), ['prompt' => '2', 'tools' => ['read_page']]);
    expect(fn () => $ops->subagentSpawn(Actor::system(), ['prompt' => '3', 'tools' => ['read_page']]))->toThrow(OperationException::class, 'At most 2');
    expect($factory->subagentRuns()->count())->toBe(2);

    $first->update(['status' => 'completed']);
    $ops->subagentSpawn(Actor::system(), ['prompt' => '3', 'tools' => ['read_page']]);
    expect($factory->subagentRuns()->count())->toBe(3);
});

test('the cap is per factory and the list only shows this factory, newest first', function () {
    [$one] = subagentFactory();
    [$two] = subagentFactory();
    config(['factory.subagents.max_concurrent' => 1]);

    $a = FactoryOperations::for($one)->subagentSpawn(Actor::system(), ['prompt' => 'one', 'tools' => ['read_page']]);
    $b = FactoryOperations::for($two)->subagentSpawn(Actor::system(), ['prompt' => 'two', 'tools' => ['read_page']]);

    expect(FactoryOperations::for($one)->subagentList()->pluck('id')->all())->toBe([$a->id])
        ->and(FactoryOperations::for($two)->subagentList()->pluck('id')->all())->toBe([$b->id])
        ->and(SubagentRun::count())->toBe(2);
});
