<?php

use App\Models\Agent;
use App\Models\FactoryChange;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A meta-factory for $owner and a dev-team factory it reaches, with an owner hired for it. */
function metaWithOwner(User $owner): array
{
    $project = grant(Project::factory()->create(), $owner);
    $meta = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Meta']);
    $meta->createDefaultAgent();
    FactoryOperations::for($meta)->templateApply(Actor::human($owner), 'meta');
    $dev = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Dev']);
    $dev->createDefaultAgent();
    FactoryOperations::for($dev)->templateApply(Actor::human($owner), 'dev-team');
    $agent = MetaFactory::for($meta->refresh())->ownerHire(Actor::human($owner), $dev);

    return [$meta, $dev->refresh(), $agent];
}

test('each meta-factory agent keeps one list: the lead its conversations, the keeper the blueprints, an owner its factory changes', function () {
    $owner = User::factory()->create();
    [$meta, $dev, $ownerAgent] = metaWithOwner($owner);

    expect($meta->lead()->list())->toBe('conversations')
        ->and($meta->agents()->where('name', 'Blueprint keeper')->first()->list())->toBe('blueprints')
        ->and($ownerAgent->list())->toBe('changes')
        // A dev team keeps every list, as before.
        ->and($dev->agents()->get()->map(fn (Agent $a) => $a->list())->unique()->all())->toBe([null]);
});

test('only a person sets an agent list, and only to a known one', function () {
    $owner = User::factory()->create();
    [$meta] = metaWithOwner($owner);
    $ops = FactoryOperations::for($meta);
    $lead = $meta->lead();

    expect(fn () => $ops->agentListSet(Actor::agent($lead), $lead, 'pages'))->toThrow(OperationException::class, 'A person')
        ->and(fn () => $ops->agentListSet(Actor::human($owner), $lead, 'everything'))->toThrow(OperationException::class, 'A list is one of')
        ->and(fn () => MetaFactory::for($meta)->blueprintChange(Actor::human($owner), 'dev-team', ['lead_list' => 'nope'], 'x'))->toThrow(OperationException::class, 'A list is one of');

    $ops->agentListSet(Actor::human($owner), $lead, null);
    expect($lead->refresh()->list())->toBeNull();
});

test('the factory page sends the open agent list, and the focus pane a blueprint or a change from it', function () {
    $owner = User::factory()->create();
    [$meta, $dev, $ownerAgent] = metaWithOwner($owner);
    $keeper = $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail();
    FactoryOperations::for($dev)->agentSettingsUpdate(Actor::human($owner), $dev->lead(), ['instructions' => 'Plan small.', 'reason' => 'Smaller plans.']);
    $change = FactoryChange::query()->where('factory_id', $dev->id)->latest('id')->firstOrFail();

    $this->actingAs($owner)->get("/factories/{$meta->uuid}?m={$keeper->handle}&blueprint=dev-team")->assertInertia(fn (Assert $page) => $page
        ->where('agent.list', 'blueprints')
        ->where('agentList.kind', 'blueprints')
        ->where('agentList.blueprints.0.key', 'dev-team')
        ->where('agentList.blueprints.0.factories', 1)
        ->where('blueprint.key', 'dev-team')
        ->where('blueprint.counts.agents', 4)
        ->where('blueprint.counts.factories', 1)
        ->where('blueprint.running.0.name', 'Dev')
        ->where('blueprint.agents.1.duty', 'developer'));

    $this->actingAs($owner)->get("/factories/{$meta->uuid}?m={$ownerAgent->handle}&change={$change->id}")->assertInertia(fn (Assert $page) => $page
        ->where('agentList.kind', 'changes')
        ->where('agentList.factory.name', 'Dev')
        ->where('change.id', $change->id)
        ->where('change.factory.name', 'Dev')
        ->where('change.reason', 'Smaller plans.'));

    // A change in a factory no owner of this meta-factory keeps, and any of it in an ordinary factory, is not shown.
    $other = FactoryInstance::factory()->for($dev->project, 'project')->create();
    $other->createDefaultAgent();
    FactoryOperations::for($other)->agentSettingsUpdate(Actor::human($owner), $other->lead(), ['instructions' => 'x']);
    $foreign = FactoryChange::query()->where('factory_id', $other->id)->latest('id')->value('id');
    $this->actingAs($owner)->get("/factories/{$meta->uuid}?change={$foreign}")->assertInertia(fn (Assert $page) => $page->where('change', null));
    $this->actingAs($owner)->get("/factories/{$dev->uuid}?blueprint=dev-team&change={$change->id}")->assertInertia(fn (Assert $page) => $page->where('blueprint', null)->where('change', null)->where('agentList', null));
});

test('factory_registry says where things stand in one call', function () {
    $owner = User::factory()->create();
    [$meta, $dev, $ownerAgent] = metaWithOwner($owner);
    MetaFactory::for($meta)->blueprintChange(Actor::human($owner), 'dev-team', ['mission' => 'Better.'], 'Clearer.');

    $r = callTool('factory_registry', $meta->lead(), []);
    $devTeam = collect($r['blueprints'])->firstWhere('key', 'dev-team');
    expect($devTeam)->toMatchArray(['active' => 1, 'drafts' => [2], 'factories' => 1])
        ->and($r['factories'][0])->toMatchArray(['name' => 'Dev', 'owner' => $ownerAgent->handle, 'blueprint' => ['key' => 'dev-team', 'version' => 1], 'spent_today' => 0])
        ->and($r['waiting_on_person'])->toBe(['approvals' => 0, 'decisions' => 0, 'drafts' => 1]);

    // The lead has it; an ordinary factory's lead does not, and the operation refuses outside the meta-factory.
    expect(callTool('factory_registry', $dev->lead(), [])['error'])->toContain('not enabled');
});

test('focus_ui points the person at something that exists, and the page follows a request from the last minute', function () {
    $owner = User::factory()->create();
    [$meta, $dev, $ownerAgent] = metaWithOwner($owner);
    $lead = $meta->lead();
    $keeper = $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail();

    expect(callTool('focus_ui', $keeper, ['target' => 'blueprint:dev-team:1']))->toMatchArray(['focus' => 'blueprint:dev-team:1', 'query' => 'blueprint=dev-team&v=1'])
        ->and(callTool('focus_ui', $keeper, ['target' => 'blueprint:nope'])['error'])->toContain('no blueprint:nope')
        ->and(callTool('focus_ui', $keeper, ['target' => 'rm -rf'])['error'])->toContain('Focus one of')
        ->and(callTool('focus_ui', $lead, ['target' => 'C-9'])['error'])->toContain('no C-9');

    // An owner shows only its own factory's changes.
    FactoryOperations::for($dev)->agentSettingsUpdate(Actor::human($owner), $dev->lead(), ['instructions' => 'Plan small.']);
    $change = FactoryChange::query()->where('factory_id', $dev->id)->latest('id')->value('id');
    expect(callTool('focus_ui', $ownerAgent, ['target' => "change:{$change}"])['query'])->toBe("change={$change}")
        ->and(callTool('focus_ui', $keeper, ['target' => "change:{$change}"])['error'])->toContain('no change');

    $event = $meta->events()->where('kind', 'ui.focus')->latest('id')->firstOrFail();
    $this->actingAs($owner)->get("/factories/{$meta->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('focus.id', $event->id)->where('focus.query', "change={$change}")->where('focus.by', "agent:{$ownerAgent->name}"));

    $this->travel(2)->minutes();
    $this->actingAs($owner)->get("/factories/{$meta->uuid}")->assertInertia(fn (Assert $page) => $page->where('focus', null));
});

test('an ordinary factory does not give focus_ui or the meta tools to new agents', function () {
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $lead = $factory->createDefaultAgent();

    expect($lead->tools()->wherePivot('enabled', true)->pluck('name')->all())->not->toContain('focus_ui', 'factory_registry');
});

test('a blueprint shows every harness, with exactly the tools its team starts with on and the rest off', function () {
    $owner = User::factory()->create();
    [$meta, $dev] = metaWithOwner($owner);

    $by = collect(MetaFactory::for($meta)->blueprintDetail('dev-team')['harnesses'])->keyBy('group');

    // The view matches what a factory made from the blueprint really has on.
    $real = $dev->agents()->get()->flatMap(fn (Agent $a) => $a->tools()->wherePivot('enabled', true)->pluck('name'))->unique()->sort()->values()->all();
    expect($by->flatMap(fn (array $h) => $h['on'])->unique()->sort()->values()->all())->toBe($real)
        ->and($by['Coding tools']['agents'])->toContain('Developer', 'Tester')
        ->and($by['Meta factory']['on'])->toBe([])
        ->and($by['Meta factory']['tools'])->toBe(20);

    $metaHarnesses = collect(MetaFactory::for($meta)->blueprintDetail('meta')['harnesses'])->keyBy('group');
    expect($metaHarnesses['Meta factory']['agents'])->toEqualCanonicalizing(['Lead', 'Blueprint keeper'])
        ->and($metaHarnesses['Factory control']['on'])->toContain('focus_ui');
});

test('the resources pane follows the agent\'s harnesses: a person switches the Pages tools on, and the pages list shows', function () {
    $owner = User::factory()->create();
    [$meta, , $ownerAgent] = metaWithOwner($owner);
    $ops = FactoryOperations::for($meta);
    $pageTools = ToolDefinition::query()->whereIn('name', ToolRegistry::harnessTools(['pages']))->pluck('id');
    $switch = fn (bool $on) => $ownerAgent->tools()->get()->mapWithKeys(fn ($t) => [$t->id => (bool) $t->pivot->enabled])
        ->replace($pageTools->mapWithKeys(fn ($id) => [$id => $on]))->all();
    $harnesses = fn () => $this->actingAs($owner)->get("/factories/{$meta->uuid}?m={$ownerAgent->handle}")->inertiaProps('agent.harnesses');

    expect($harnesses())->not->toContain('pages');

    $ops->agentToolsSet(Actor::human($owner), $ownerAgent, $switch(true));
    expect($harnesses())->toContain('pages')->toContain('team');

    // An agent cannot switch a harness on for itself.
    expect(fn () => $ops->agentToolsSet(Actor::agent($ownerAgent), $ownerAgent, $switch(false)))->toThrow(OperationException::class);
    expect($ownerAgent->refresh()->harnesses())->toContain('pages');
});

test('the meta blueprint gives each agent only the harnesses it works with', function () {
    $owner = User::factory()->create();
    [$meta, , $ownerAgent] = metaWithOwner($owner);
    $keeper = $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail();

    expect($meta->lead()->harnesses())->toContain('team', 'meta')->not->toContain('pages')->not->toContain('work-items')
        ->and($keeper->harnesses())->toContain('pages', 'meta')->not->toContain('work-items')
        ->and($ownerAgent->harnesses())->toContain('team', 'meta')->not->toContain('pages')->not->toContain('work-items')
        // The tools the blueprint names stay on.
        ->and($ownerAgent->tools()->wherePivot('enabled', true)->pluck('name'))->toContain('read_factory', 'change_factory');
});

test('a blueprint switches off only known harnesses, and never the core', function () {
    $owner = User::factory()->create();
    [$meta] = metaWithOwner($owner);
    $change = fn (array $body) => fn () => MetaFactory::for($meta)->blueprintChange(Actor::human($owner), 'dev-team', $body, 'x');

    expect($change(['lead_harnesses_off' => ['nope']]))->toThrow(OperationException::class, 'Harnesses to switch off')
        ->and($change(['lead_harnesses_off' => ['factory']]))->toThrow(OperationException::class, 'Harnesses to switch off');
});

test('an owner whose factory is gone gets an empty change list with no factory, not a half list the page cannot draw', function () {
    $owner = User::factory()->create();
    [$meta, $dev, $ownerAgent] = metaWithOwner($owner);
    $dev->purge();
    $dev->delete();

    $this->actingAs($owner)->get("/factories/{$meta->uuid}?m={$ownerAgent->handle}")->assertInertia(fn (Assert $p) => $p
        ->where('agentList.kind', 'changes')
        ->where('agentList.factory', null)
        ->where('agentList.changes', []));
});

test('a person gives an owner its change log back or takes it away, and only a list that agent can keep', function () {
    $owner = User::factory()->create();
    [$meta, $dev, $ownerAgent] = metaWithOwner($owner);
    $put = fn (string $handle, ?string $list) => $this->actingAs($owner)->put("/factories/{$meta->uuid}/agent/list?m={$handle}", ['list' => $list]);

    $put($ownerAgent->handle, null)->assertSessionHasNoErrors();
    expect($ownerAgent->refresh()->list())->toBeNull();
    $this->actingAs($owner)->get("/factories/{$meta->uuid}/settings?m={$ownerAgent->handle}")->assertJsonPath('settings.agent.lists', ['blueprints', 'changes']);

    $put($ownerAgent->handle, 'changes')->assertSessionHasNoErrors();
    expect($ownerAgent->refresh()->list())->toBe('changes');

    // Pages is a harness, not a list; the lead owns no factory, so it cannot keep a change log.
    $put($ownerAgent->handle, 'pages')->assertSessionHasErrors('list');
    $put($meta->lead()->handle, 'changes')->assertSessionHasErrors('list');
    // A dev team has no blueprints to keep.
    $this->actingAs($owner)->put("/factories/{$dev->uuid}/agent/list", ['list' => 'blueprints'])->assertSessionHasErrors('list');
});
