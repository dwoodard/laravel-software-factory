<?php

use App\Models\Agent;
use App\Models\CollectionRecord;
use App\Models\FactoryCollection;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\Collections;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Support\Blueprints;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        ->and(Blueprints::find('notes', 2)->body['lead_tools'])->toEqualCanonicalizing(Collections::TOOLS);

    MetaFactory::for($meta)->blueprintActivate(Actor::human($owner), 'notes', 2);
    $factory = MetaFactory::for($meta)->spinUp(Actor::human($owner), 'notes', 'Notes factory');
    $lead = $factory->lead();

    $saved = callTool('collection_save', $lead, ['collection' => 'notes', 'data' => ['title' => 'First', 'body' => '# Hello', 'pinned' => true]]);
    expect($saved['saved'])->toBe('new')
        ->and($saved['record'])->toMatchArray(['title' => 'First', 'body' => '# Hello', 'pinned' => true, 'update_count' => 0]);
    $id = $saved['record']['id'];

    expect(callTool('collection_list', $lead, [])['collections'][0])->toMatchArray(['key' => 'notes', 'records' => 1])
        ->and(callTool('collection_list', $lead, ['collection' => 'notes'])['records'][0]['id'])->toBe($id)
        ->and(callTool('collection_read', $lead, ['collection' => 'notes', 'id' => $id])['record']['body'])->toBe('# Hello');

    $settings = $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertOk()->json('collections');
    expect($settings[0]['name'])->toBe('Notes')->and($settings[0]['items'][0]['title'])->toBe('First');

    expect(callTool('collection_delete', $lead, ['collection' => 'notes', 'id' => $id]))->toBe(['deleted' => $id, 'collection' => 'notes'])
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
        ->and(callTool('collection_save', $dev->lead(), ['collection' => 'notes', 'data' => ['title' => 'x']])['error'])->toBe('This tool is not enabled for this agent.');
});

test('a change keeps the other fields and counts the update; a bad value is refused', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $lead = factoryFrom($owner, 'notes')->lead();
    $id = callTool('collection_save', $lead, ['collection' => 'notes', 'data' => ['title' => 'First', 'body' => 'Body']])['record']['id'];

    $changed = callTool('collection_save', $lead, ['collection' => 'notes', 'id' => $id, 'data' => ['title' => 'Renamed']]);
    expect($changed['saved'])->toBe('changed')
        ->and($changed['record'])->toMatchArray(['title' => 'Renamed', 'body' => 'Body', 'update_count' => 1, 'updated_by' => $lead->name]);

    expect(callTool('collection_save', $lead, ['collection' => 'notes', 'data' => ['body' => 'No title']])['error'])->toContain('needs title')
        ->and(callTool('collection_save', $lead, ['collection' => 'notes', 'data' => ['title' => 'x', 'pinned' => 'yes']])['error'])->toContain('pinned is true or false')
        ->and(callTool('collection_save', $lead, ['collection' => 'notes', 'data' => ['title' => 'x', 'colour' => 'red']])['error'])->toContain('no field colour')
        ->and(callTool('collection_save', $lead, ['collection' => 'tasks', 'data' => ['title' => 'x']])['error'])->toContain('no collection "tasks"')
        ->and(callTool('collection_read', $lead, ['collection' => 'notes', 'id' => $id + 99])['error'])->toContain('no record');
});

test('a collection holds at most the configured number of records', function () {
    config(['factory.collections.max_records' => 1]);
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $lead = factoryFrom($owner, 'notes')->lead();

    callTool('collection_save', $lead, ['collection' => 'notes', 'data' => ['title' => 'One']]);
    expect(callTool('collection_save', $lead, ['collection' => 'notes', 'data' => ['title' => 'Two']])['error'])->toContain('at most 1 records')
        ->and(CollectionRecord::query()->count())->toBe(1);
});

test('one factory cannot reach another factory\'s records', function () {
    $owner = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $a = factoryFrom($owner, 'notes', 'A');
    $b = factoryFrom($owner, 'notes', 'B');
    $id = callTool('collection_save', $a->lead(), ['collection' => 'notes', 'data' => ['title' => 'Secret of A']])['record']['id'];

    expect(callTool('collection_read', $b->lead(), ['collection' => 'notes', 'id' => $id])['error'])->toContain('no record')
        ->and(callTool('collection_delete', $b->lead(), ['collection' => 'notes', 'id' => $id])['error'])->toContain('no record')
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
    callTool('collection_save', $factory->lead(), ['collection' => 'notes', 'data' => ['title' => 'Kept']]);

    $log = ['key' => 'log', 'name' => 'Log', 'fields' => [['name' => 'entry', 'type' => 'text', 'required' => true], ['name' => 'on', 'type' => 'date']]];
    MetaFactory::for($meta)->blueprintChange(Actor::agent($keeper), 'notes', ['collections' => [$log]], 'Swap notes for a log.');
    MetaFactory::for($meta)->blueprintActivate(Actor::human($owner), 'notes', 3);
    $result = MetaFactory::for($meta)->upgrade(Actor::human($owner), $factory);

    expect($result['changed'])->toContain('collection added: Log')
        ->and(array_column(Collections::for($factory)->list(), 'key'))->toBe(['notes', 'log'])
        ->and(Collections::for($factory)->records('notes')[0]['title'])->toBe('Kept')
        ->and(callTool('collection_save', $factory->lead(), ['collection' => 'log', 'data' => ['entry' => 'x', 'on' => '2026-02-30']])['error'])->toContain('a date');
});

test('a person deletes a record in Settings, and a project member who is not an owner cannot', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    [$meta, $keeper] = collectionsMeta($owner);
    notesBlueprint($owner, $keeper, $meta);
    $factory = factoryFrom($owner, 'notes');
    grant($factory->project, $viewer, 'viewer');
    $id = callTool('collection_save', $factory->lead(), ['collection' => 'notes', 'data' => ['title' => 'Old']])['record']['id'];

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
    callTool('collection_save', $factory->lead(), ['collection' => 'notes', 'data' => ['title' => 'Gone']]);

    $factory->purge();

    expect(FactoryCollection::query()->count())->toBe(0)->and(CollectionRecord::query()->count())->toBe(0);
});
