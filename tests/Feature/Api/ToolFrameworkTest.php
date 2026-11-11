<?php

use App\Agents\FactoryAgent;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Tools\AgentToolAdapter;
use App\Tools\Platform\CreateWorkItem;
use App\Tools\Platform\ListWorkItems;
use App\Tools\Platform\ReadPage;
use App\Tools\Platform\WritePage;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Tools\Request as ToolRequest;
use Laravel\Sanctum\Sanctum;

function toolContext(array $enable = [], bool $approved = true): ToolContext
{
    ToolRegistry::sync();
    $factory = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create(['name' => 'Ada']);
    $ids = ToolDefinition::query()->whereIn('name', $enable)->pluck('id');
    ToolDefinition::query()->whereIn('name', $enable)->update(['approved' => $approved]);
    $agent->tools()->sync($ids->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());

    return new ToolContext($factory, $agent, $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 'c']), User::factory()->create());
}

test('syncing registers the shipped tools as approved and can be repeated', function () {
    ToolRegistry::sync();
    ToolRegistry::sync();

    expect(ToolDefinition::count())->toBe(5)->and(ToolDefinition::where('approved', true)->count())->toBe(5)
        ->and(ToolDefinition::where('name', 'write_page')->first()->contract['read_only'])->toBeFalse()
        ->and(ToolDefinition::where('name', 'read_page')->first()->contract['read_only'])->toBeTrue();
});

test('a new factory agent starts with the read-only tools only', function () {
    $me = User::factory()->create();
    $project = grant(Project::factory()->create(), $me);
    Sanctum::actingAs($me);

    $id = $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'F', 'slug' => 'f'])->assertCreated()->json('data.id');
    $enabled = FactoryInstance::find($id)->agents()->first()->tools()->wherePivot('enabled', true)->pluck('name')->sort()->values()->all();

    expect($enabled)->toBe(['list_pages', 'list_work_items', 'read_page']);
});

test('a tool that is not enabled for the agent is refused and the refusal is recorded', function () {
    $context = toolContext(['list_work_items']);

    $result = app(ToolExecutor::class)->execute(app(CreateWorkItem::class), $context, ['title' => 'sneaky']);

    expect($result)->toBe(['error' => 'This tool is not enabled for this agent.'])
        ->and($context->factory->workItems()->count())->toBe(0)
        ->and(ToolCall::first()->status)->toBe('denied')
        ->and($context->factory->events()->where('kind', 'tool.denied')->count())->toBe(1);
});

test('an unapproved tool is refused even when it is switched on', function () {
    $context = toolContext(['create_work_item'], approved: false);

    $result = app(ToolExecutor::class)->execute(app(CreateWorkItem::class), $context, ['title' => 'x']);

    expect($result)->toHaveKey('error')->and($context->factory->workItems()->count())->toBe(0);
});

test('an enabled tool runs inside the agent factory and the call is recorded', function () {
    $context = toolContext(['create_work_item']);

    $result = app(ToolExecutor::class)->execute(app(CreateWorkItem::class), $context, ['title' => 'Fix login', 'description' => 'It 500s']);

    $item = $context->factory->workItems()->firstOrFail();
    expect($result['work_item']['id'])->toBe($item->id)->and($item->conversation_id)->toBe($context->conversation->id)->and($item->status)->toBe('pending');

    $call = ToolCall::firstOrFail();
    expect($call->tool)->toBe('create_work_item')->and($call->status)->toBe('completed')->and($call->input['title'])->toBe('Fix login')
        ->and($call->output['work_item']['id'])->toBe($item->id)->and($call->user_id)->toBe($context->user->id);
    expect($context->factory->events()->where('kind', 'tool.completed')->count())->toBe(1);
});

test('bad arguments are reported to the model as data and recorded as failed', function () {
    $context = toolContext(['create_work_item']);

    $result = app(ToolExecutor::class)->execute(app(CreateWorkItem::class), $context, ['description' => 'no title']);

    expect($result['error'])->toContain('Invalid arguments')->and(ToolCall::first()->status)->toBe('failed')->and($context->factory->workItems()->count())->toBe(0);
});

test('a tool cannot reach another factory even when the model names one', function () {
    $context = toolContext(['read_page', 'list_work_items', 'write_page']);
    $other = FactoryInstance::factory()->for($context->factory->project, 'project')->create();
    $foreignPage = $other->pages()->create(['title' => 'Secret', 'html' => 'private']);
    $other->workItems()->create(['title' => 'Elsewhere']);
    $executor = app(ToolExecutor::class);

    expect($executor->execute(app(ReadPage::class), $context, ['id' => $foreignPage->id]))->toHaveKey('error')
        ->and($executor->execute(app(ListWorkItems::class), $context, ['factory_id' => $other->id]))->toBe(['work_items' => []])
        ->and($executor->execute(app(WritePage::class), $context, ['id' => $foreignPage->id, 'title' => 'x', 'html' => 'hijack']))->toHaveKey('error');

    expect($foreignPage->refresh()->html)->toBe('private');
});

test('no tool lets the model choose which factory or project it acts on', function () {
    foreach (ToolRegistry::all() as $name => $tool) {
        $keys = array_keys($tool->schema(new JsonSchemaTypeFactory));
        expect(array_intersect($keys, ['factory', 'factory_id', 'project', 'project_id', 'agent_id', 'user_id']))->toBe([], "{$name} exposes a scope argument");
    }
});

test('write_page creates and updates pages as the agent', function () {
    $context = toolContext(['write_page', 'read_page']);
    $executor = app(ToolExecutor::class);

    $created = $executor->execute(app(WritePage::class), $context, ['title' => 'Report', 'html' => '<h1>One</h1>']);
    $executor->execute(app(WritePage::class), $context, ['id' => $created['id'], 'title' => 'Report', 'html' => '<h1>Two</h1>']);

    $page = $context->factory->pages()->firstOrFail();
    expect($context->factory->pages()->count())->toBe(1)->and($page->html)->toBe('<h1>Two</h1>')->and($page->updated_by)->toBe('Ada')
        ->and($executor->execute(app(ReadPage::class), $context, ['id' => $page->id])['html'])->toBe('<h1>Two</h1>');
});

test('the agent is offered only its approved and enabled tools, and calls go through the executor', function () {
    $context = toolContext(['list_work_items', 'create_work_item']);
    $context->agent->tools()->updateExistingPivot(ToolDefinition::where('name', 'create_work_item')->value('id'), ['enabled' => false]);

    $tools = collect((new FactoryAgent($context->agent, $context))->tools());
    expect($tools)->toHaveCount(1)->and($tools->first())->toBeInstanceOf(AgentToolAdapter::class)->and($tools->first()->name())->toBe('list_work_items');

    $context->factory->workItems()->create(['title' => 'Visible']);
    $json = json_decode((string) $tools->first()->handle(new ToolRequest([])), true);

    expect($json['work_items'][0]['title'])->toBe('Visible')->and(ToolCall::where('tool', 'list_work_items')->count())->toBe(1);
    expect(collect((new FactoryAgent($context->agent))->tools()))->toHaveCount(0);
});

test('a bad filter is refused with the allowed values so the model can retry', function () {
    $context = toolContext(['list_work_items']);
    $context->factory->workItems()->create(['title' => 'Visible']);
    $executor = app(ToolExecutor::class);

    expect($executor->execute(app(ListWorkItems::class), $context, ['status' => 'open']))->toHaveKey('error')
        ->and($executor->execute(app(ListWorkItems::class), $context, ['status' => 'pending'])['work_items'])->toHaveCount(1)
        ->and($executor->execute(app(ListWorkItems::class), $context, [])['work_items'])->toHaveCount(1);
});
