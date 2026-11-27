<?php

use App\Agents\FactoryAgent;
use App\Models\Agent;
use App\Models\CollectionRecord;
use App\Models\FactoryCollection;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\Collections;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Services\AgentRuntimes\ClaudeCliRuntime;
use App\Services\AgentRuntimes\CliRuntime;
use App\Services\AgentToolServer;
use App\Support\Blueprints;
use App\Support\MessagePresenter;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const NOTES = ['key' => 'notes', 'name' => 'Notes', 'about' => 'Short notes the team keeps.', 'fields' => [
    ['name' => 'title', 'type' => 'text', 'required' => true],
    ['name' => 'body', 'type' => 'markdown'],
    ['name' => 'pinned', 'type' => 'boolean'],
]];

/** The meta-factory of $owner's project and its blueprint keeper. */
function collectionsMeta(User $owner): array
{
    $meta = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create(['name' => 'Meta']);
    $meta->createDefaultAgent();
    FactoryOperations::for($meta)->templateApply(Actor::human($owner), 'meta');

    return [$meta->refresh(), $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail()];
}

/** A factory of $owner's started from the active version of blueprint $key. */
function factoryFrom(User $owner, string $key, string $name = 'Notes factory'): FactoryInstance
{
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create(['name' => $name]);
    $factory->createDefaultAgent();
    FactoryOperations::for($factory)->templateApply(Actor::human($owner), $key);

    return $factory->refresh();
}

/** A "notes" blueprint cloned from the empty one, with the Notes collection, active. */
function notesBlueprint(User $owner, Agent $keeper, FactoryInstance $meta): void
{
    $ops = MetaFactory::for($meta);
    $ops->blueprintClone(Actor::agent($keeper), 'empty', 'notes', 'Notes factory', reason: 'A factory that keeps notes.');
    $ops->blueprintChange(Actor::agent($keeper), 'notes', ['collections' => [NOTES]], 'Add the notes harness.');
    $ops->blueprintActivate(Actor::human($owner), 'notes', 2);
}

test('the keeper adds a notes harness as data, one yes activates it, and a factory spun up from it has Notes', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    MetaFactory::for($meta)->blueprintClone(Actor::agent($keeper), 'empty', 'notes', 'Notes factory', reason: 'A factory that keeps notes.');

    $drafted = callTool('change_blueprint', $keeper, ['key' => 'notes', 'changes' => ['collections' => [NOTES]], 'reason' => 'Add the notes harness.']);
    expect($drafted['status'])->toBe('draft')
        ->and(Blueprints::find('notes', 2)->body['collections'][0]['key'])->toBe('notes');

    MetaFactory::for($meta)->blueprintActivate(Actor::human($owner), 'notes', 2);
    $factory = MetaFactory::for($meta)->spinUp(Actor::human($owner), 'notes', 'Notes factory');
    $lead = $factory->lead();
    expect($lead->tools()->wherePivot('enabled', true)->whereIn('name', ['notes_save', 'notes_list', 'notes_read', 'notes_delete'])->pluck('name')->all())
        ->toEqualCanonicalizing(['notes_save', 'notes_list', 'notes_read', 'notes_delete']);

    $saved = callTool('notes_save', $lead, ['title' => 'First', 'body' => '# Hello', 'pinned' => true]);
    expect($saved['saved'])->toBe('new')
        ->and($saved['record'])->toMatchArray(['title' => 'First', 'body' => '# Hello', 'pinned' => true, 'update_count' => 0]);
    $id = $saved['record']['id'];

    expect(callTool('notes_list', $lead, [])['records'][0]['id'])->toBe($id)
        ->and(callTool('notes_read', $lead, ['id' => $id])['record']['body'])->toBe('# Hello');

    $settings = $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertOk()->json('collections');
    expect($settings[0]['name'])->toBe('Notes')->and($settings[0]['items'][0]['title'])->toBe('First');

    expect(callTool('notes_delete', $lead, ['id' => $id]))->toBe(['deleted' => $id])
        ->and(CollectionRecord::query()->count())->toBe(0)
        ->and(FactoryEvent::query()->where('factory_id', $factory->id)->whereIn('kind', ['collection.defined', 'collection.saved', 'collection.deleted'])->pluck('kind')->all())
        ->toEqualCanonicalizing(['collection.defined', 'collection.saved', 'collection.deleted']);
});

test('a factory from another blueprint has no collections and no collection tools', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $dev = factoryFrom($owner, 'dev-team', 'Dev');

    expect(FactoryCollection::query()->where('factory_id', $dev->id)->exists())->toBeFalse()
        ->and(ToolRegistry::find('notes_save', $dev))->toBeNull()
        ->and(array_keys(AgentToolServer::toolsFor($dev->lead())))->not->toContain('notes_save');
});

test('a change keeps the other fields and counts the update; a bad value is refused', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $lead = factoryFrom($owner, 'notes')->lead();
    $id = callTool('notes_save', $lead, ['title' => 'First', 'body' => 'Body'])['record']['id'];

    $changed = callTool('notes_save', $lead, ['id' => $id, 'title' => 'Renamed']);
    expect($changed['saved'])->toBe('changed')
        ->and($changed['record'])->toMatchArray(['title' => 'Renamed', 'body' => 'Body', 'update_count' => 1, 'updated_by' => $lead->name]);

    expect(callTool('notes_save', $lead, ['body' => 'No title'])['error'])->toContain('needs title')
        ->and(callTool('notes_save', $lead, ['title' => 'x', 'pinned' => 'yes'])['error'])->toContain('pinned is true or false')
        ->and(callTool('notes_save', $lead, ['title' => 'x', 'colour' => 'red'])['record'])->not->toHaveKey('colour')
        ->and(callTool('notes_read', $lead, ['id' => $id + 99])['error'])->toContain('no record');
});

test('a collection holds at most the configured number of records', function () {
    config(['factory.collections.max_records' => 1]);
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $lead = factoryFrom($owner, 'notes')->lead();

    callTool('notes_save', $lead, ['title' => 'One']);
    expect(callTool('notes_save', $lead, ['title' => 'Two'])['error'])->toContain('at most 1 records')
        ->and(CollectionRecord::query()->count())->toBe(1);
});

test('one factory cannot reach another factory\'s records', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $a = factoryFrom($owner, 'notes', 'A');
    $b = factoryFrom($owner, 'notes', 'B');
    $id = callTool('notes_save', $a->lead(), ['title' => 'Secret of A'])['record']['id'];

    expect(callTool('notes_read', $b->lead(), ['id' => $id])['error'])->toContain('no record')
        ->and(callTool('notes_delete', $b->lead(), ['id' => $id])['error'])->toContain('no record')
        ->and(CollectionRecord::query()->whereKey($id)->exists())->toBeTrue();
});

test('a blueprint refuses a collection it could not run', function (array $collection, string $message) {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);

    expect(fn () => MetaFactory::for($meta)->blueprintChange(Actor::agent($keeper), 'empty', ['collections' => [$collection]], 'x'))
        ->toThrow(OperationException::class, $message);
})->with([
    'a bad key' => [['key' => 'My Notes', 'name' => 'Notes', 'fields' => [['name' => 'title', 'type' => 'text']]], 'collection key'],
    'an unknown type' => [['key' => 'notes', 'name' => 'Notes', 'fields' => [['name' => 'title', 'type' => 'code']]], 'needs a type'],
    'a reserved field' => [['key' => 'notes', 'name' => 'Notes', 'fields' => [['name' => 'created_by', 'type' => 'text']]], 'bad field name'],
    'no fields' => [['key' => 'notes', 'name' => 'Notes', 'fields' => []], 'list of 1 to'],
]);

test('only a person gives a factory collections', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    $factory = factoryFrom($owner, 'empty');

    expect(fn () => Collections::for($factory)->apply(Actor::agent($factory->lead()), [NOTES], 'x'))->toThrow(OperationException::class, 'Only a person')
        ->and(FactoryCollection::query()->count())->toBe(0);
});

test('an upgrade gives a running factory the blueprint\'s collections and keeps one the blueprint dropped', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');
    callTool('notes_save', $factory->lead(), ['title' => 'Kept']);

    $log = ['key' => 'log', 'name' => 'Log', 'fields' => [['name' => 'entry', 'type' => 'text', 'required' => true], ['name' => 'on', 'type' => 'date']]];
    MetaFactory::for($meta)->blueprintChange(Actor::agent($keeper), 'notes', ['collections' => [$log]], 'Swap notes for a log.');
    MetaFactory::for($meta)->blueprintActivate(Actor::human($owner), 'notes', 3);
    $result = MetaFactory::for($meta)->upgrade(Actor::human($owner), $factory);

    expect($result['changed'])->toContain('collection added: Log')
        ->and(array_column(Collections::for($factory)->list(), 'key'))->toBe(['notes', 'log'])
        ->and(Collections::for($factory)->records('notes')[0]['title'])->toBe('Kept')
        ->and(callTool('log_save', $factory->lead(), ['entry' => 'x', 'on' => '2026-02-30'])['error'])->toContain('a date');
});

test('a person deletes a record in Settings, and a project member who is not an owner cannot', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');
    grant($factory->project, $viewer, 'viewer');
    $id = callTool('notes_save', $factory->lead(), ['title' => 'Old'])['record']['id'];

    $this->actingAs($viewer)->delete("/factories/{$factory->uuid}/collections/notes/records/{$id}")->assertForbidden();
    $this->actingAs($owner)->delete("/factories/{$factory->uuid}/collections/notes/records/{$id}")->assertSessionHasNoErrors();

    expect(CollectionRecord::query()->count())->toBe(0)
        ->and(FactoryEvent::query()->where('kind', 'collection.deleted')->value('actor'))->toBe($owner->name);
});

test('purging a factory removes its collections and records', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');
    callTool('notes_save', $factory->lead(), ['title' => 'Gone']);

    $factory->purge();

    expect(FactoryCollection::query()->count())->toBe(0)->and(CollectionRecord::query()->count())->toBe(0);
});

test('a collection\'s tools are its own: named after it, grouped under its name, and listed only in its factory', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');
    $dev = factoryFrom($owner, 'dev-team', 'Dev');

    $tools = collect($this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->json('settings.tools'))->keyBy('name');
    expect($tools['notes_save']['group'])->toBe('Notes')
        ->and(array_column($tools['notes_save']['params'], 'name'))->toEqualCanonicalizing(['id', 'title', 'body', 'pinned'])
        ->and(collect($this->actingAs($owner)->getJson("/factories/{$dev->uuid}/settings")->json('settings.tools'))->pluck('name'))->not->toContain('notes_save')
        ->and(ToolRegistry::find('notes_save', $factory)->readOnly())->toBeFalse()
        ->and(ToolRegistry::find('notes_list', $factory)->readOnly())->toBeTrue();
});

test('a collection key that would take a platform tool\'s name is refused', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);

    expect(fn () => MetaFactory::for($meta)->blueprintChange(Actor::agent($keeper), 'empty', ['collections' => [['key' => 'team', 'name' => 'Team', 'fields' => [['name' => 'title', 'type' => 'text']]]]], 'x'))
        ->toThrow(OperationException::class, 'team_read');
});

test('a blueprint that still names the old shared tools has them dropped', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);

    $b = MetaFactory::for($meta)->blueprintChange(Actor::agent($keeper), 'empty', ['collections' => [NOTES], 'lead_tools' => [...Collections::LEGACY_TOOLS, 'focus_ui']], 'x');
    expect($b->body['lead_tools'])->toBe(['focus_ui']);
});

test('the Settings tab gets a record\'s markdown in full, while an agent\'s list cuts it short', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');
    $body = str_repeat('Long body. ', 60);
    callTool('notes_save', $factory->lead(), ['title' => 'Long', 'body' => $body]);

    $items = $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->json('collections.0.items');
    expect($items[0]['body'])->toBe($body)
        ->and(mb_strlen(callTool('notes_list', $factory->lead(), [])['records'][0]['body']))->toBeLessThan(mb_strlen($body));
});

test('every page knows each factory\'s collections, for their hotkeys and Cmd+K entries', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');

    $this->actingAs($owner)->get('/factories')->assertInertia(fn ($page) => $page
        ->where('factoryLinks', fn ($links) => collect($links)->firstWhere('uuid', $factory->uuid)['collections'] === [['key' => 'notes', 'name' => 'Notes']]
            && collect($links)->firstWhere('uuid', $meta->uuid)['collections'] === []));
});

test('an agent is told where people see its collections, in its prompt and with every CLI message', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $lead = factoryFrom($owner, 'notes')->lead();
    $lead->update(['runtime' => 'claude-cli', 'model' => 'haiku']);

    $section = collect(FactoryAgent::sections($lead->fresh()))->firstWhere('key', 'collections');
    expect($section['text'])->toContain('- Notes: notes_save, notes_list, notes_read, notes_delete. People see it in Settings, Notes.');

    $sent = (new ReflectionMethod(CliRuntime::class, 'withTeam'))->invoke(app(ClaudeCliRuntime::class), $lead->fresh(), 'How do I see these notes?');
    expect($sent)->toContain('People see it in Settings, Notes.')->toEndWith("\n\nHow do I see these notes?");

    // A factory without collections is told nothing about them.
    $dev = factoryFrom($owner, 'dev-team', 'Dev')->lead();
    expect(collect(FactoryAgent::sections($dev))->firstWhere('key', 'collections'))->toBeNull();
});

test('a CLI reply shows the calls made for it, each with its duration, and an approval as waiting', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');
    $lead = $factory->lead();
    $conversation = $factory->conversations()->create(['agent_id' => $lead->id, 'started_by_user_id' => $owner->id, 'title' => 'c']);
    $call = fn (string $tool, string $status, int $ms, $at) => ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $lead->id, 'conversation_id' => $conversation->id,
        'tool' => $tool, 'status' => $status, 'input' => ['title' => 'x'], 'output' => $status === 'completed' ? ['record' => ['id' => 1], 'saved' => 'new'] : null, 'duration_ms' => $ms, 'created_at' => $at]);
    $reply = fn ($at) => DB::table('agent_conversation_messages')->insert(['id' => (string) Str::uuid7(), 'conversation_id' => $conversation->id, 'agent' => 'x', 'role' => 'assistant', 'content' => 'ok',
        'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => $at, 'updated_at' => $at]);

    $call('notes_list', 'completed', 9, now()->subMinutes(10));
    $reply(now()->subMinutes(9));
    $call('notes_save', 'completed', 41, now()->subMinutes(5));
    $call('update_team_member', 'approval_required', 7, now()->subMinutes(5));
    $reply(now()->subMinutes(4));

    $presenter = new MessagePresenter($conversation);
    $rows = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('created_at')->get()->map(fn ($m) => $presenter->present($m, [])['tools']);
    expect(array_column($rows[0], 'name'))->toBe(['notes_list'])
        ->and(array_map(fn (array $t): array => [$t['name'], $t['status'], $t['duration_ms']], $rows[1]))->toBe([['notes_save', 'completed', 41], ['update_team_member', 'waiting', 7]])
        ->and($rows[1][0]['gist'])->toBe('saved notes record 1');
});
