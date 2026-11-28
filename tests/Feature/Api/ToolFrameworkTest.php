<?php

use App\Agents\FactoryAgent;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Services\ModelCapabilities;
use App\Tools\AgentToolAdapter;
use App\Tools\FactoryTool;
use App\Tools\Platform\Cron\CreateCronJob;
use App\Tools\Platform\Cron\DeleteCronJob;
use App\Tools\Platform\Pages\CreateFolder;
use App\Tools\Platform\Pages\DeletePage;
use App\Tools\Platform\Pages\MovePage;
use App\Tools\Platform\Pages\ReadPage;
use App\Tools\Platform\Pages\WritePage;
use App\Tools\Platform\Settings\GetSettings;
use App\Tools\Platform\Settings\ListModels;
use App\Tools\Platform\Settings\SetTheme;
use App\Tools\Platform\Settings\UpdateSettings;
use App\Tools\Platform\WorkItems\ClearWorkItems;
use App\Tools\Platform\WorkItems\CreateWorkItem;
use App\Tools\Platform\WorkItems\ListWorkItems;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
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

    expect(ToolDefinition::count())->toBe(75)->and(ToolDefinition::where('approved', true)->count())->toBe(75)
        ->and(ToolDefinition::where('name', 'write_page')->first()->contract['read_only'])->toBeFalse()
        ->and(ToolDefinition::where('name', 'read_page')->first()->contract['read_only'])->toBeTrue();
});

test('a sync leaves a revoked tool revoked', function () {
    ToolRegistry::sync();
    ToolDefinition::where('name', 'write_page')->update(['approved' => false]);

    ToolRegistry::sync();

    expect(ToolDefinition::where('name', 'write_page')->value('approved'))->toBeFalse()
        ->and(ToolDefinition::where('approved', true)->count())->toBe(74);
});

test('a new factory agent starts with the core tools while the default is the wildcard', function () {
    $me = User::factory()->create();
    $project = grant(Project::factory()->create(), $me);
    Sanctum::actingAs($me, ['*']);

    $id = $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'F', 'slug' => 'f'])->assertCreated()->json('data.id');
    $enabled = FactoryInstance::find($id)->agents()->first()->tools()->wherePivot('enabled', true)->pluck('name')->sort()->values()->all();

    // The core tools only. The coding tools, the meta-factory's and any tool outside the core (such as the collection
    // tools) start off: a blueprint names them, or a person switches them on.
    expect($enabled)->toBe(collect(ToolRegistry::CORE)->sort()->values()->all())
        ->and($enabled)->not->toContain('collection_save');

    // A named list limits it again.
    config(['factory.default_tools' => ['list_pages']]);
    $limited = FactoryInstance::factory()->for($project, 'project')->create()->createDefaultAgent();
    expect($limited->tools()->wherePivot('enabled', true)->pluck('name')->all())->toBe(['list_pages']);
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
    // The meta-factory's tools name other factories by design. Their reach is checked in the operations (MetaFactoryTest).
    foreach (array_diff_key(ToolRegistry::all(), array_flip(ToolRegistry::META)) as $name => $tool) {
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
    // A hosted provider, so whether tools are offered does not depend on which local model this machine has.
    config(['factory.default_provider' => 'anthropic', 'ai.providers.anthropic.driver' => 'anthropic']);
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

test('a preset gives a factory its mission, lifecycle and a real agent prompt', function () {
    $me = User::factory()->create();
    $project = grant(Project::factory()->create(), $me);
    Sanctum::actingAs($me, ['*']);

    $this->getJson('/api/v1/factory-presets')->assertOk()->assertJsonCount(6, 'data')->assertJsonPath('data.0.key', 'code-review');

    $id = $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Fix login test', 'slug' => 'fix-login', 'preset' => 'test-fixer'])->assertCreated()
        ->assertJsonPath('data.lifecycle', 'temporary')->json('data.id');
    $agent = FactoryInstance::find($id)->agents()->firstOrFail();

    expect($agent->name)->toBe('Test fixer')->and($agent->instructions)->toContain('failing test')->toContain('How you work:')->not->toContain('Lorem');
    $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'X', 'slug' => 'x', 'preset' => 'nope'])->assertUnprocessable();
});

test('an agent needs approval to delete a folder with content, once per approval', function () {
    // Deciding an approval tells the conversation that asked. Here the agent only acknowledges, and the call is made again by hand.
    FactoryAgent::fake(['Noted.']);
    $context = toolContext(['delete_page', 'list_pages']);
    $factory = $context->factory;
    $folder = $factory->pages()->create(['title' => 'Reports', 'kind' => 'folder']);
    $factory->pages()->create(['title' => 'Q1', 'kind' => 'page', 'parent_id' => $folder->id]);
    $executor = app(ToolExecutor::class);
    $delete = app(DeletePage::class);

    $first = $executor->execute($delete, $context, ['id' => $folder->id]);
    $again = $executor->execute($delete, $context, ['id' => $folder->id]);

    expect($first['approval_required'])->toBeTrue()->and($again['approval_id'])->toBe($first['approval_id'])
        ->and($factory->pages()->count())->toBe(2)->and(ApprovalRequest::count())->toBe(1)
        ->and(ToolCall::where('status', 'approval_required')->count())->toBe(2);

    // The agent cannot approve its own request. A person can.
    $approval = ApprovalRequest::firstOrFail();
    expect(fn () => FactoryOperations::for($factory)->decideApproval(Actor::agent($context->agent), $approval, true))
        ->toThrow(OperationException::class);
    FactoryOperations::for($factory)->decideApproval(Actor::human(User::factory()->create()), $approval, true);

    expect($executor->execute($delete, $context, ['id' => $folder->id])['deleted'])->toBe(2)->and($factory->pages()->count())->toBe(0)
        ->and($approval->refresh()->status)->toBe('consumed');

    // A second folder needs its own approval. The first one was used up.
    $other = $factory->pages()->create(['title' => 'More', 'kind' => 'folder']);
    $factory->pages()->create(['title' => 'x', 'parent_id' => $other->id]);
    expect($executor->execute($delete, $context, ['id' => $other->id])['approval_required'])->toBeTrue()->and($factory->pages()->count())->toBe(2);
});

test('an agent clearing several work items needs approval, and only pending ones with no run in progress go', function () {
    // Deciding an approval tells the conversation that asked. Here the agent only acknowledges, and the call is made again by hand.
    FactoryAgent::fake(['Noted.']);
    $context = toolContext(['clear_work_items']);
    $factory = $context->factory;
    $pending = $factory->workItems()->createMany([['title' => 'a'], ['title' => 'b']]);
    $done = $factory->workItems()->create(['title' => 'c', 'status' => 'completed']);
    $executor = app(ToolExecutor::class);
    $clear = app(ClearWorkItems::class);

    expect($executor->execute($clear, $context, [])['approval_required'])->toBeTrue()->and($factory->workItems()->where('status', 'pending')->count())->toBe(2)
        // The person sees which items, not only how many, beside the call the agent made.
        ->and(ApprovalRequest::firstOrFail()->requested_action)->toMatchArray(['items' => ["#{$pending[0]->id} a (pending)", "#{$pending[1]->id} b (pending)"], 'tool' => 'clear_work_items']);

    FactoryOperations::for($factory)->decideApproval(Actor::human(User::factory()->create()), ApprovalRequest::firstOrFail(), true);

    expect($executor->execute($clear, $context, [])['dismissed'])->toBe(2)->and($done->refresh()->status)->toBe('completed')
        ->and($pending->every(fn ($i) => $i->refresh()->status === 'dismissed'))->toBeTrue();

    // One item, or none, needs no approval.
    $factory->workItems()->create(['title' => 'd']);
    expect($executor->execute($clear, $context, [])['dismissed'])->toBe(1)->and($executor->execute($clear, $context, [])['dismissed'])->toBe(0);
});

test('an agent may delete a single page and a person may delete a folder without being asked', function () {
    $context = toolContext(['delete_page']);
    $page = $context->factory->pages()->create(['title' => 'Note', 'kind' => 'page']);

    expect(app(ToolExecutor::class)->execute(app(DeletePage::class), $context, ['id' => $page->id])['deleted'])->toBe(1);

    $folder = $context->factory->pages()->create(['title' => 'F', 'kind' => 'folder']);
    $context->factory->pages()->create(['title' => 'child', 'parent_id' => $folder->id]);
    $deleted = FactoryOperations::for($context->factory)->pageDelete(Actor::human(User::factory()->create()), $folder);

    expect($deleted)->toBe(2)->and(ApprovalRequest::count())->toBe(0);
});

test('an expired approval cannot be decided or used', function () {
    $context = toolContext(['delete_page']);
    $folder = $context->factory->pages()->create(['title' => 'F', 'kind' => 'folder']);
    $context->factory->pages()->create(['title' => 'c', 'parent_id' => $folder->id]);
    $executor = app(ToolExecutor::class);
    $delete = app(DeletePage::class);

    $executor->execute($delete, $context, ['id' => $folder->id]);
    $this->travel(25)->hours();

    expect(fn () => FactoryOperations::for($context->factory)->decideApproval(Actor::human(User::factory()->create()), ApprovalRequest::firstOrFail(), true))
        ->toThrow(OperationException::class);
    expect($executor->execute($delete, $context, ['id' => $folder->id])['approval_required'])->toBeTrue()->and(ApprovalRequest::count())->toBe(2);
});

test('a model that cannot call tools is given none, so the conversation still works', function () {
    $context = toolContext(['list_work_items']);
    $context->agent->update(['provider' => 'ollama', 'model' => 'no-tools-model']);
    Http::fake(fn ($request) => Http::response(['capabilities' => $request['model'] === 'tool-model' ? ['completion', 'tools'] : ['completion']]));

    expect(collect((new FactoryAgent($context->agent->refresh(), $context))->tools()))->toHaveCount(0);

    $context->agent->update(['model' => 'tool-model']);

    expect(collect((new FactoryAgent($context->agent->refresh(), $context))->tools()))->toHaveCount(1);
});

test('an unreachable model server counts as no tool support and hosted providers are assumed to support tools', function () {
    $capabilities = app(ModelCapabilities::class);
    Http::fake(fn () => throw new ConnectionException('down'));

    expect($capabilities->supportsTools('ollama', 'anything'))->toBeFalse()->and($capabilities->supportsTools('gemini', 'any'))->toBeTrue();
});

test('an agent can schedule jobs, but only a few per hour, and with a valid schedule', function () {
    $context = toolContext(['create_cron_job']);
    $executor = app(ToolExecutor::class);
    $create = app(CreateCronJob::class);

    $bad = $executor->execute($create, $context, ['name' => 'x', 'schedule' => 'nope', 'prompt' => 'p']);
    expect($bad['error'] ?? null)->not->toBeNull()->and($context->factory->cronJobs()->count())->toBe(0);

    foreach (range(1, config('factory.cron.agent_creates_per_hour')) as $i) {
        expect($executor->execute($create, $context, ['name' => "j{$i}", 'schedule' => '*/15 * * * *', 'prompt' => 'p'])['id'])->toBeInt();
    }
    $over = $executor->execute($create, $context, ['name' => 'extra', 'schedule' => '*/15 * * * *', 'prompt' => 'p']);

    expect($over['error'] ?? null)->not->toBeNull()->and($context->factory->cronJobs()->count())->toBe(config('factory.cron.agent_creates_per_hour'));

    // People are not limited.
    FactoryOperations::for($context->factory)->cronCreate(Actor::human(User::factory()->create()), ['name' => 'h', 'schedule' => '0 * * * *', 'prompt' => 'p']);
    expect($context->factory->cronJobs()->count())->toBe(config('factory.cron.agent_creates_per_hour') + 1);
});

test('an agent at the hourly limit is told when the next job can be created, and that a delete frees no place', function () {
    $this->travelTo('2026-11-22 21:15:08');
    $context = toolContext(['create_cron_job', 'delete_cron_job']);
    $executor = app(ToolExecutor::class);
    $create = fn (string $name) => $executor->execute(app(CreateCronJob::class), $context, ['name' => $name, 'schedule' => '0 2 * * *', 'prompt' => 'p']);
    $delete = fn (int $id) => $executor->execute(app(DeleteCronJob::class), $context, ['id' => $id]);

    // Below the limit a delete says nothing more.
    $first = $create('one');
    expect($delete($first['id']))->toBe(['deleted' => 1]);

    $this->travel(10)->minutes();
    $second = $create('two');
    $create('three');

    // The place that opens first belongs to the oldest create, an hour after it, rounded up to the minute.
    $this->travel(2)->minutes();
    expect($create('four')['error'])->toContain('3 scheduled jobs per hour', 'next one can be created at 22:16 UTC', 'Deleting a job does not free a place', 'Do not try again before then');

    $deleted = $delete($second['id']);
    expect($deleted['deleted'])->toBe(1)->and($deleted['note'])->toContain('does not free a place', '22:16 UTC')
        ->and($create('two again')['error'])->toContain('22:16 UTC');

    // Once the oldest create is an hour old there is a place again.
    $this->travelTo('2026-11-22 22:16:00');
    expect($create('two again')['id'])->toBeInt()
        ->and($create('five')['error'])->toContain('22:26 UTC');

    // The limit is a setting.
    config(['factory.cron.agent_creates_per_hour' => 5]);
    expect($create('five')['id'])->toBeInt()->and($create('six')['id'])->toBeInt()
        ->and($create('seven')['error'])->toContain('5 scheduled jobs per hour');
});

test('an agent deletes a scheduled job with the tool, but cannot reach another factory\'s job', function () {
    $context = toolContext(['delete_cron_job']);
    $executor = app(ToolExecutor::class);
    $delete = app(DeleteCronJob::class);
    $job = $context->factory->cronJobs()->create(['name' => 'nightly', 'schedule' => '0 2 * * *', 'prompt' => 'p']);
    $foreign = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create()->cronJobs()->create(['name' => 'theirs', 'schedule' => '0 2 * * *', 'prompt' => 'p']);

    expect($executor->execute($delete, $context, ['id' => $job->id])['deleted'])->toBe(1)->and($job->fresh())->toBeNull()->and(ApprovalRequest::count())->toBe(0);
    expect($executor->execute($delete, $context, ['id' => $foreign->id])['error'] ?? null)->not->toBeNull()->and($foreign->fresh())->not->toBeNull();
});

test('an agent can set its own theme, but only to a known one', function () {
    $context = toolContext(['set_theme']);
    $executor = app(ToolExecutor::class);
    $tool = app(SetTheme::class);

    expect($executor->execute($tool, $context, ['theme' => 'neon'])['error'] ?? null)->not->toBeNull()
        ->and(FactoryOperations::for($context->factory)->theme())->toBe('default');

    expect($executor->execute($tool, $context, ['theme' => 'midnight'])['theme'])->toBe('midnight')
        ->and(FactoryOperations::for($context->factory)->theme($context->agent->fresh()))->toBe('midnight')
        ->and(FactoryOperations::for($context->factory)->theme())->toBe('default')
        ->and($context->factory->events()->where('kind', 'settings.updated')->where('actor', 'agent:Ada')->count())->toBe(1);
});

test('an agent reads and changes its own settings with the tool, with no approval step', function () {
    $context = toolContext(['get_settings', 'update_settings']);
    $executor = app(ToolExecutor::class);
    $agent = $context->agent;
    $agent->update(['instructions' => 'Be brief']);

    $read = $executor->execute(app(GetSettings::class), $context, []);
    expect($read['name'])->toBe('Ada')->and($read['instructions'])->toBe('Be brief')->and($read['themes'])->toBe(FactoryOperations::THEMES);

    $update = app(UpdateSettings::class);
    $result = $executor->execute($update, $context, ['reasoning' => 'high', 'compact_at_pct' => 50, 'context_bar' => 'full', 'instructions' => 'Be thorough', 'model' => 'qwen/qwen3.8-27b', 'context_window' => 16384, 'reason' => 'The person asked for more depth.']);
    $agent->refresh();

    expect($result['updated'])->toHaveCount(6)->and($agent->instructions)->toBe('Be thorough')->and($agent->model)->toBe('qwen/qwen3.8-27b')
        ->and($agent->reasoning)->toBe('high')->and($agent->context['compact_at_pct'])->toBe(50)->and($agent->context['bar'])->toBe('full')->and($agent->context['window'])->toBe(16384)
        ->and(ApprovalRequest::count())->toBe(0);

    // Thresholds must stay in order.
    expect($executor->execute($update, $context, ['force_at_pct' => 40])['error'] ?? null)->not->toBeNull();

    // Without the tool enabled for the agent, the call is refused.
    $agent->tools()->sync([]);
    expect($executor->execute($update, $context, ['reasoning' => 'low'])['error'] ?? null)->not->toBeNull()->and($agent->refresh()->reasoning)->toBe('high');
});

test('an agent lists the models it can switch to, with what each can do, and can switch with update_settings', function () {
    config(['ai.providers.lmstudio' => ['driver' => 'openai', 'key' => 'lm-studio', 'url' => 'http://lm.test:1234/v1', 'catalog' => 'lmstudio'], 'ai.providers.groq.key' => 'k',
        'ai.providers.openai.key' => null, 'ai.providers.gemini.key' => null, 'ai.providers.anthropic.key' => null, 'ai.providers.openrouter.key' => null, 'ai.providers.mistral.key' => null,
        'ai.providers.ollama.url' => '']);
    Cache::flush();
    Http::fake([
        'lm.test:1234/api/v0/models' => Http::response(['data' => [
            ['id' => 'openai/gpt-oss-20b', 'type' => 'llm', 'capabilities' => ['tool_use'], 'max_context_length' => 131072, 'state' => 'loaded'],
            ['id' => 'qwen/qwen3.8-27b', 'type' => 'vlm', 'capabilities' => ['tool_use'], 'max_context_length' => 262144, 'state' => 'not-loaded'],
            ['id' => 'text-embedding-nomic', 'type' => 'embeddings', 'capabilities' => [], 'max_context_length' => 2048, 'state' => 'not-loaded'],
        ]]),
        'api.groq.com/*' => Http::response(['data' => [['id' => 'llama-3.3-70b-versatile']]]),
    ]);
    $context = toolContext(['list_models', 'update_settings']);
    $executor = app(ToolExecutor::class);
    $tool = app(ListModels::class);

    $all = $executor->execute($tool, $context, []);
    $lm = collect($all['providers'])->firstWhere('name', 'lmstudio');
    $groq = collect($all['providers'])->firstWhere('name', 'groq');
    expect($lm['models'])->toBe([
        ['id' => 'openai/gpt-oss-20b', 'tools' => true, 'vision' => false, 'context' => 131072, 'loaded' => true],
        ['id' => 'qwen/qwen3.8-27b', 'tools' => true, 'vision' => true, 'context' => 262144, 'loaded' => false],
    ])->and($lm['local'])->toBeTrue()
        // A hosted provider shows only a count until it is asked for by name.
        ->and($groq['model_count'])->toBe(1)->and($groq)->not->toHaveKey('models');

    $vision = $executor->execute($tool, $context, ['provider' => 'lmstudio', 'vision' => true]);
    expect(array_column($vision['providers'][0]['models'], 'id'))->toBe(['qwen/qwen3.8-27b']);
    expect($executor->execute($tool, $context, ['provider' => 'groq'])['providers'][0]['models'])->toHaveCount(1);

    // It then switches with update_settings.
    $executor->execute(app(UpdateSettings::class), $context, ['provider' => 'lmstudio', 'model' => 'qwen/qwen3.8-27b', 'reason' => 'It needs a bigger model.']);
    expect($executor->execute($tool, $context, [])['current'])->toBe(['provider' => 'lmstudio', 'model' => 'qwen/qwen3.8-27b']);
});

test('an agent organizes pages: creates folders, places pages in them and moves them, within its own factory', function () {
    $context = toolContext(['create_folder', 'move_page', 'write_page']);
    $executor = app(ToolExecutor::class);
    $factory = $context->factory;

    $folder = $executor->execute(app(CreateFolder::class), $context, ['title' => 'Reports']);
    $inner = $executor->execute(app(CreateFolder::class), $context, ['title' => '2026', 'parent_id' => $folder['id']]);
    $page = $executor->execute(app(WritePage::class), $context, ['title' => 'Q1', 'html' => '<p>x</p>', 'parent_id' => $inner['id']]);
    expect($factory->pages()->find($page['id'])->parent_id)->toBe($inner['id']);

    $move = app(MovePage::class);
    expect($executor->execute($move, $context, ['id' => $page['id']])['parent_id'])->toBeNull();
    expect($executor->execute($move, $context, ['id' => $page['id'], 'parent_id' => $folder['id']])['parent_id'])->toBe($folder['id']);
    expect($executor->execute($move, $context, ['id' => $folder['id'], 'parent_id' => $inner['id']])['error'] ?? null)->not->toBeNull();

    $foreign = FactoryInstance::factory()->for(Project::factory()->create(), 'project')->create()->pages()->create(['title' => 'Theirs', 'kind' => 'folder']);
    expect($executor->execute($move, $context, ['id' => $page['id'], 'parent_id' => $foreign->id])['error'] ?? null)->not->toBeNull()
        ->and($executor->execute($move, $context, ['id' => $foreign->id])['error'] ?? null)->not->toBeNull();
});

test('an agent moves several pages in one call, and a bad one stops them all', function () {
    $context = toolContext(['move_page']);
    $executor = app(ToolExecutor::class);
    $folder = $context->factory->pages()->create(['title' => 'F', 'kind' => 'folder']);
    $one = $context->factory->pages()->create(['title' => '1', 'kind' => 'page']);
    $two = $context->factory->pages()->create(['title' => '2', 'kind' => 'page']);
    $move = app(MovePage::class);

    expect($executor->execute($move, $context, ['ids' => [$one->id, $two->id, 999999], 'parent_id' => $folder->id])['error'] ?? null)->not->toBeNull();
    expect($one->refresh()->parent_id)->toBeNull();

    expect($executor->execute($move, $context, ['ids' => [$one->id, $two->id], 'parent_id' => $folder->id])['moved'])->toBe(2)
        ->and($one->refresh()->parent_id)->toBe($folder->id)->and($two->refresh()->parent_id)->toBe($folder->id);
    expect($executor->execute($move, $context, [])['error'] ?? null)->not->toBeNull();
});

test('batch tools do many things in one call, and refuse the whole batch when one part is bad', function () {
    $context = toolContext(['create_work_item', 'create_folder', 'write_page', 'read_page', 'delete_page', 'create_cron_job', 'delete_cron_job']);
    $executor = app(ToolExecutor::class);
    $factory = $context->factory;

    // Work items: all or none.
    $items = $executor->execute(app(CreateWorkItem::class), $context, ['items' => [['title' => 'One', 'description' => 'a'], ['title' => 'Two']]]);
    expect($items['work_items'])->toHaveCount(2)->and($factory->workItems()->count())->toBe(2);
    expect($executor->execute(app(CreateWorkItem::class), $context, ['items' => [['title' => 'Fine'], ['description' => 'no title']]])['error'] ?? null)->not->toBeNull()
        ->and($factory->workItems()->count())->toBe(2);
    expect($executor->execute(app(CreateWorkItem::class), $context, ['title' => 'Single'])['work_item']['title'])->toBe('Single');
    expect($executor->execute(app(CreateWorkItem::class), $context, [])['error'] ?? null)->not->toBeNull();

    // Folders and pages.
    $folders = $executor->execute(app(CreateFolder::class), $context, ['items' => [['title' => 'A'], ['title' => 'B']]])['folders'];
    expect($folders)->toHaveCount(2);
    $written = $executor->execute(app(WritePage::class), $context, ['pages' => [
        ['title' => 'P1', 'html' => '<p>1</p>', 'parent_id' => $folders[0]['id']], ['title' => 'P2', 'html' => '<p>2</p>', 'parent_id' => $folders[1]['id']],
    ]])['pages'];
    expect($written)->toHaveCount(2)->and($factory->pages()->find($written[1]['id'])->parent_id)->toBe($folders[1]['id']);
    $before = $factory->pages()->count();
    expect($executor->execute(app(WritePage::class), $context, ['pages' => [['title' => 'Ok', 'html' => 'x'], ['id' => 999999, 'title' => 'Missing', 'html' => 'y']]])['error'] ?? null)->not->toBeNull()
        ->and($factory->pages()->count())->toBe($before);

    // Reading several: what exists comes back, and what does not is listed.
    $read = $executor->execute(app(ReadPage::class), $context, ['ids' => [$written[0]['id'], 999999, $written[1]['id']]]);
    expect(array_column($read['pages'], 'title'))->toBe(['P1', 'P2'])->and($read['not_found'])->toBe([999999]);

    // Deleting several, and a bad id stops them all.
    expect($executor->execute(app(DeletePage::class), $context, ['ids' => [$written[0]['id'], 999999]])['error'] ?? null)->not->toBeNull()
        ->and($factory->pages()->find($written[0]['id']))->not->toBeNull();
    expect($executor->execute(app(DeletePage::class), $context, ['ids' => [$written[0]['id'], $written[1]['id']]]))->toBe(['deleted' => 2, 'requested' => 2]);

    // Scheduled jobs: the hourly limit still counts every job in a batch.
    $created = $executor->execute(app(CreateCronJob::class), $context, ['jobs' => [
        ['name' => 'a', 'schedule' => '*/5 * * * *', 'prompt' => 'p'], ['name' => 'b', 'schedule' => '0 * * * *', 'prompt' => 'p'],
    ]])['jobs'];
    expect($created)->toHaveCount(2);
    expect($executor->execute(app(CreateCronJob::class), $context, ['jobs' => array_fill(0, 2, ['name' => 'x', 'schedule' => '0 1 * * *', 'prompt' => 'p'])])['error'] ?? null)->not->toBeNull()
        ->and($factory->cronJobs()->count())->toBe(2);
    expect($executor->execute(app(DeleteCronJob::class), $context, ['ids' => array_column($created, 'id')])['deleted'])->toBe(2)->and($factory->cronJobs()->count())->toBe(0);
});

test('deleting a folder with content in a batch still asks a person, and the request is kept', function () {
    $context = toolContext(['delete_page']);
    $executor = app(ToolExecutor::class);
    $factory = $context->factory;
    $folder = $factory->pages()->create(['title' => 'Reports', 'kind' => 'folder']);
    $factory->pages()->create(['title' => 'Q1', 'kind' => 'page', 'parent_id' => $folder->id]);
    $plain = $factory->pages()->create(['title' => 'Loose', 'kind' => 'page']);
    $delete = app(DeletePage::class);

    $first = $executor->execute($delete, $context, ['ids' => [$plain->id, $folder->id]]);
    expect($first['approval_required'])->toBeTrue()->and(ApprovalRequest::count())->toBe(1)->and($factory->pages()->count())->toBe(3);

    FactoryOperations::for($factory)->decideApproval(Actor::human(User::factory()->create()), ApprovalRequest::firstOrFail(), true);
    expect($executor->execute($delete, $context, ['ids' => [$plain->id, $folder->id]])['deleted'])->toBe(3)->and($factory->pages()->count())->toBe(0);
});

/** A tool that is not shipped with the platform, enabled and approved for a fresh agent, running $handle. */
function probeTool(Closure $handle): array
{
    $context = toolContext();
    $tool = new class($handle) implements FactoryTool
    {
        public function __construct(private Closure $handle) {}

        public static function name(): string
        {
            return 'probe';
        }

        public function version(): string
        {
            return '1';
        }

        public function group(): string
        {
            return 'Test';
        }

        public function description(): string
        {
            return 'Test tool.';
        }

        public function readOnly(): bool
        {
            return true;
        }

        public function schema(JsonSchema $schema): array
        {
            return [];
        }

        public function rules(): array
        {
            return [];
        }

        public function handle(ToolContext $context, array $input): array
        {
            return ($this->handle)();
        }
    };
    $definition = ToolDefinition::query()->create(['name' => 'probe', 'version' => '1', 'contract' => [], 'approved' => true]);
    $context->agent->tools()->attach($definition->id, ['enabled' => true]);

    return [$tool, $context];
}

test('a call is recorded as running before the tool starts and settled when it ends', function () {
    $seen = null;
    [$tool, $context] = probeTool(function () use (&$seen) {
        $seen = ToolCall::query()->pluck('status')->all();

        return ['ok' => true];
    });

    app(ToolExecutor::class)->execute($tool, $context, []);

    expect($seen)->toBe(['running'])->and(ToolCall::count())->toBe(1)
        ->and(ToolCall::first()->status)->toBe('completed')->and(ToolCall::first()->output)->toBe(['ok' => true]);
});

test('a tool that throws leaves one failed call and the model sees the error', function () {
    [$tool, $context] = probeTool(fn () => throw new RuntimeException('disk full'));

    $result = app(ToolExecutor::class)->execute($tool, $context, []);

    expect($result)->toBe(['error' => 'disk full'])->and(ToolCall::count())->toBe(1)
        ->and(ToolCall::first()->status)->toBe('failed')->and(ToolCall::first()->error)->toBe('disk full');
});

test('a yes to dismiss some work items does not dismiss a different set of the same size', function () {
    FactoryAgent::fake(['Noted.']);
    $context = toolContext(['clear_work_items']);
    $factory = $context->factory;
    [$a, $b] = $factory->workItems()->createMany([['title' => 'a'], ['title' => 'b']])->all();
    $executor = app(ToolExecutor::class);
    $person = Actor::human(User::factory()->create());

    $executor->execute(app(ClearWorkItems::class), $context, []);
    FactoryOperations::for($factory)->decideApproval($person, ApprovalRequest::firstOrFail(), true);
    // Before the agent uses its yes, one item goes and another arrives: still two, but not the two the person saw.
    FactoryOperations::for($factory)->workItemDismiss($person, $b);
    $c = $factory->workItems()->create(['title' => 'c']);

    expect($executor->execute(app(ClearWorkItems::class), $context, [])['approval_required'] ?? false)->toBeTrue()
        ->and($a->refresh()->status)->toBe('pending')->and($c->refresh()->status)->toBe('pending');
});
