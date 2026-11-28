<?php

use App\Jobs\ReplyToConversation;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\BlueprintChange;
use App\Models\Decision;
use App\Models\FactoryBlueprint;
use App\Models\FactoryChange;
use App\Models\FactoryInstance;
use App\Models\MailboxMessage;
use App\Models\Project;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Support\Blueprints;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** The server's meta-factory, started from the meta blueprint by $owner, in a project they own. */
function metaFactory(User $owner, ?Project $project = null): FactoryInstance
{
    $factory = FactoryInstance::factory()->for($project ?? grant(Project::factory()->create(), $owner), 'project')->create(['name' => 'Meta']);
    $factory->createDefaultAgent();
    FactoryOperations::for($factory)->templateApply(Actor::human($owner), 'meta');

    return $factory->refresh();
}

/** A dev-team factory in a project $owner owns. */
function devFactory(User $owner, ?Project $project = null, string $name = 'Dev'): FactoryInstance
{
    $factory = FactoryInstance::factory()->for($project ?? grant(Project::factory()->create(), $owner), 'project')->create(['name' => $name]);
    $factory->createDefaultAgent();
    FactoryOperations::for($factory)->templateApply(Actor::human($owner), 'dev-team');

    return $factory->refresh();
}

function keeper(FactoryInstance $meta): Agent
{
    return $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail();
}

/** A person approves the newest pending approval in the factory. */
function approveLatest(FactoryInstance $factory, User $owner): void
{
    $approval = ApprovalRequest::query()->where('factory_id', $factory->id)->where('status', 'pending')->latest('id')->firstOrFail();
    FactoryOperations::for($factory)->decideApproval(Actor::human($owner), $approval, true);
}

test('blueprints are seeded from the templates in code once, as active version 1 with a change log', function () {
    Blueprints::seed();
    Blueprints::seed();

    expect(FactoryBlueprint::query()->where('key', 'dev-team')->count())->toBe(1)
        ->and(Blueprints::active('dev-team')->version)->toBe(1)
        ->and(Blueprints::active('meta')->body['members'][0]['name'])->toBe('Blueprint keeper')
        ->and(Blueprints::activeKeys())->toBe(['dev-team', 'empty', 'meta'])
        ->and(BlueprintChange::query()->where('kind', 'seed')->count())->toBe(3);
});

test('a factory records the blueprint version it started from', function () {
    $owner = User::factory()->create();
    $factory = devFactory($owner);

    expect($factory->blueprint())->toBe(['key' => 'dev-team', 'version' => 1])
        ->and($factory->settings['template'])->toBe('dev-team')
        ->and($factory->isMeta())->toBeFalse();
});

test('a factory started from a template before blueprints existed is on its version 1', function () {
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create(['settings' => ['template' => 'dev-team']]);
    $plain = FactoryInstance::factory()->for($factory->project, 'project')->create();

    expect($factory->blueprint())->toBe(['key' => 'dev-team', 'version' => 1])->and($plain->blueprint())->toBeNull();
});

test('the meta template makes the meta-factory: a lead and a keeper with the meta tools, and only one per server', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);

    $lead = $meta->lead();
    expect($meta->isMeta())->toBeTrue()
        ->and($meta->agents()->orderBy('id')->pluck('name')->all())->toBe(['Lead', 'Blueprint keeper'])
        ->and($lead->instructions)->toContain('meta-factory')
        ->and($lead->tools()->wherePivot('enabled', true)->pluck('name')->all())->toContain('hire_factory_owner', 'mailbox_send')
        ->and(keeper($meta)->tools()->wherePivot('enabled', true)->pluck('name')->all())->toContain('change_blueprint', 'spin_up_factory')->not->toContain('hire_factory_owner');

    // An ordinary factory's agents never start with the meta tools.
    $dev = devFactory($owner);
    foreach ($dev->agents as $agent) {
        expect(array_intersect(ToolRegistry::META, $agent->tools()->wherePivot('enabled', true)->pluck('name')->all()))->toBe([], $agent->name);
    }

    $second = FactoryInstance::factory()->for($meta->project, 'project')->create();
    $second->createDefaultAgent();
    expect(fn () => FactoryOperations::for($second)->templateApply(Actor::human($owner), 'meta'))->toThrow(OperationException::class, 'already has a meta-factory');
});

test('only the meta-factory runs meta operations, and its tools refuse in any other factory', function () {
    $owner = User::factory()->create();
    $dev = devFactory($owner);

    expect(fn () => MetaFactory::for($dev))->toThrow(OperationException::class, 'Only the meta-factory');

    // A person switched a meta tool on for an ordinary lead: the operation still refuses.
    $lead = $dev->lead();
    $lead->tools()->syncWithoutDetaching([ToolDefinition::query()->where('name', 'clone_blueprint')->value('id') => ['enabled' => true]]);
    expect(callTool('clone_blueprint', $lead, ['from' => 'dev-team', 'key' => 'x', 'name' => 'X', 'reason' => 'try'])['error'])->toContain('Only the meta-factory');
});

test('the keeper clones and changes a blueprint as drafts, and nothing starts from a draft until a person activates it', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $keeper = keeper($meta);

    $cloned = callTool('clone_blueprint', $keeper, ['from' => 'dev-team', 'key' => 'notes-team', 'name' => 'Notes team', 'reason' => 'A team for team notes.']);
    expect($cloned['blueprint'])->toBe('notes-team v1')->and($cloned['status'])->toBe('draft')
        ->and(Blueprints::activeKeys())->not->toContain('notes-team');

    $members = Blueprints::find('notes-team')->body['members'];
    $members[] = ['name' => 'Notes keeper', 'lane' => 'Keeps the team notes.', 'tools' => ['write_page', 'read_page']];
    $changed = callTool('change_blueprint', $keeper, ['key' => 'notes-team', 'changes' => ['members' => $members, 'mission' => 'Keep the team notes.'], 'reason' => 'Add a notes keeper.']);
    expect($changed['blueprint'])->toBe('notes-team v2');

    $log = Blueprints::changes('notes-team');
    expect(array_column($log, 'kind'))->toBe(['change', 'clone'])
        ->and($log[0]['after'])->toHaveKeys(['mission', 'member:Notes keeper'])
        ->and($log[0]['decided_by'])->toBe('agent:Blueprint keeper')
        ->and($meta->events()->where('kind', 'blueprint.change')->count())->toBe(1);

    // The keeper cannot activate. A person can, and the version before it is retired.
    $ops = MetaFactory::for($meta);
    expect(fn () => $ops->blueprintActivate(Actor::agent($keeper), 'notes-team', 2))->toThrow(OperationException::class, 'Only a person');
    $ops->blueprintActivate(Actor::human($owner), 'notes-team', 1);
    $ops->blueprintActivate(Actor::human($owner), 'notes-team', 2);
    expect(FactoryBlueprint::query()->where('key', 'notes-team')->orderBy('version')->pluck('status')->all())->toBe(['retired', 'active']);

    // A new factory from the template now gets version 2's team.
    $factory = FactoryInstance::factory()->for($meta->project, 'project')->create();
    $factory->createDefaultAgent();
    FactoryOperations::for($factory)->templateApply(Actor::human($owner), 'notes-team');
    expect($factory->refresh()->blueprint())->toBe(['key' => 'notes-team', 'version' => 2])
        ->and($factory->agents()->pluck('name')->all())->toContain('Notes keeper');
});

test('a blueprint change that would not make a working team is refused, and an agent must say why', function () {
    $owner = User::factory()->create();
    $keeper = keeper(metaFactory($owner));
    $change = fn (array $changes, string $reason = 'because') => callTool('change_blueprint', $keeper, ['key' => 'dev-team', 'changes' => $changes, 'reason' => $reason]);

    expect($change(['colour' => 'red'])['error'])->toContain('does not have: colour')
        ->and($change(['runtime' => 'nope'])['error'])->toContain('A runtime is one of')
        ->and($change(['members' => [['name' => 'X', 'tools' => ['made_up_tool']]]])['error'])->toContain('Unknown tools: made_up_tool')
        ->and($change(['members' => [['name' => 'X', 'tools' => ['add_team_member']]]])['error'])->toContain('cannot have the team tools')
        ->and($change(['model' => 'sonnet'])['error'])->toContain('already says')
        ->and($change(['model' => 'opus'], '')['error'])->toContain('reason');

    expect(FactoryBlueprint::query()->where('key', 'dev-team')->count())->toBe(1);
});

test('the keeper spins up a factory only after a person says yes, and it gets the blueprint team and a report at once', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $keeper = keeper($meta);
    $input = ['blueprint' => 'dev-team', 'name' => 'Notes factory', 'mission' => 'Keep notes.'];

    // Human near the loop: a Decision for you, Yes or No, and nothing exists until the yes.
    $asked = callTool('spin_up_factory', $keeper, $input);
    $decision = Decision::query()->findOrFail($asked['decision_id']);
    expect($asked['status'])->toBe('waiting')
        ->and($decision->question)->toBe('Approve spinning up the empty factory "Notes factory" from Dev team (dev-team v1) in project '.$meta->project->name.'?')
        ->and($decision->options)->toBe(['Yes', 'No'])
        ->and(callTool('spin_up_factory', $keeper, $input)['error'])->toContain("waits on the person's answer")
        ->and(FactoryInstance::query()->where('name', 'Notes factory')->exists())->toBeFalse();

    sayYes($meta, $owner, $decision->id);
    $made = callTool('spin_up_factory', $keeper, $input);

    $factory = FactoryInstance::query()->where('name', 'Notes factory')->firstOrFail();
    expect($made['factory']['uuid'])->toBe($factory->uuid)
        ->and($factory->project_id)->toBe($meta->project_id)
        ->and($factory->mission)->toBe('Keep notes.')
        ->and($factory->blueprint())->toBe(['key' => 'dev-team', 'version' => 1])
        ->and($factory->agents()->orderBy('id')->pluck('name')->all())->toBe(['Lead', 'Developer', 'Tester', 'Reviewer'])
        ->and($meta->events()->where('kind', 'meta.spun-up')->count())->toBe(1)
        // The team was applied in the name of the person who said yes.
        ->and($factory->events()->where('kind', 'factory.template')->value('user_id'))->toBe($owner->id)
        // The report: plan, init, install, check. This project has no workspace, so init says so.
        ->and(array_column($made['report'], 'step'))->toBe(['plan', 'init', 'install', 'check'])
        ->and($made['report'][0]['detail'])->toContain('dev-team v1')
        ->and($made['report'][1])->toMatchArray(['ok' => false])
        ->and($meta->pages()->where('title', 'Spin-up report: Notes factory')->exists())->toBeTrue();

    // The yes was used once: the same call asks again.
    expect(callTool('spin_up_factory', $keeper, $input)['status'])->toBe('waiting');

    // Never the meta blueprint, and never in a project the meta-factory does not reach.
    expect(callTool('spin_up_factory', $keeper, ['blueprint' => 'meta', 'name' => 'Meta 2'])['error'])->toContain('one meta-factory');
    $elsewhere = Project::factory()->create();
    expect(callTool('spin_up_factory', $keeper, ['blueprint' => 'dev-team', 'name' => 'X', 'project_id' => $elsewhere->id])['error'])->toContain('No such project');
});

test('the meta-factory reaches only factories in projects that share an owner with its own', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $mine = devFactory($owner);
    $theirs = devFactory(User::factory()->create(), name: 'Theirs');

    $listed = callTool('list_factories', keeper($meta), []);
    expect(array_column(callTool('factory_registry', $meta->lead(), [])['factories'], 'name'))->toBe(['Dev']);
    expect(array_column($listed['factories'], 'name'))->toBe(['Dev'])
        ->and(callTool('read_factory', $meta->lead(), ['factory' => (string) $mine->id])['factory']['name'])->toBe('Dev')
        ->and(callTool('read_factory', $meta->lead(), ['factory' => $theirs->uuid])['error'])->toContain('No factory');
});

test('the lead hires one owner per factory after a person approves, and a member cannot hire', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);

    expect(callTool('hire_factory_owner', keeper($meta), ['factory' => $dev->uuid])['error'])->toContain('not enabled');
    expect(fn () => MetaFactory::for($meta)->ownerHire(Actor::agent(keeper($meta)), $dev))->toThrow(OperationException::class, 'Only the lead');

    expect(callTool('hire_factory_owner', $meta->lead(), ['factory' => $dev->uuid])['approval_required'] ?? false)->toBeTrue();
    approveLatest($meta, $owner);
    $hired = callTool('hire_factory_owner', $meta->lead(), ['factory' => $dev->uuid]);

    $ownerAgent = $meta->agents()->where('handle', $hired['owner'])->firstOrFail();
    expect($ownerAgent->name)->toBe('Owner of Dev')
        ->and(data_get($ownerAgent->settings, 'owns_factory_id'))->toBe($dev->id)
        ->and($ownerAgent->tools()->wherePivot('enabled', true)->pluck('name')->all())->toContain('change_factory', 'propose_backport', 'read_factory')
        ->and(MetaFactory::for($meta)->owners())->toBe([$dev->id => $ownerAgent->handle])
        ->and($dev->events()->where('kind', 'factory.owner')->count())->toBe(1);

    expect(fn () => MetaFactory::for($meta)->ownerHire(Actor::human($owner), $dev))->toThrow(OperationException::class, 'has an owner');
});

/** The meta-factory with an owner hired for $dev by a person. */
function hireOwner(FactoryInstance $meta, FactoryInstance $dev, User $owner): Agent
{
    return MetaFactory::for($meta)->ownerHire(Actor::human($owner), $dev);
}

test('an owner changes its factory only after a person approves that exact change, and it lands in that factory change log', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);
    $agent = hireOwner($meta, $dev, $owner);
    $input = ['agent' => 'developer', 'instructions' => 'You are the developer. Always run the test check before you finish.', 'reason' => 'Work items 12 and 14 were rejected for untested changes.'];

    expect(callTool('change_factory', $agent, $input)['approval_required'] ?? false)->toBeTrue()
        ->and($dev->agents()->where('handle', 'developer')->value('instructions'))->not->toContain('Always run the test check');

    approveLatest($meta, $owner);
    $done = callTool('change_factory', $agent, $input);
    expect($done['changed'])->toBe(['developer.instructions']);

    $row = FactoryChange::query()->where('factory_id', $dev->id)->where('kind', 'prompt')->latest('id')->firstOrFail();
    expect($dev->agents()->where('handle', 'developer')->value('instructions'))->toContain('Always run the test check')
        ->and($row->decided_by)->toBe('agent:Owner of Dev')
        ->and($row->reason)->toContain('Work items 12 and 14');

    // The approval was for that change only: a different one asks again.
    expect(callTool('change_factory', $agent, ['mission' => 'Something else.', 'reason' => 'why'])['approval_required'] ?? false)->toBeTrue();

    // Another agent of the meta-factory is not an owner, and an owner reaches only its own factory.
    expect(fn () => MetaFactory::for($meta)->factoryChange(Actor::agent(keeper($meta)), ['mission' => 'x'], 'r'))->toThrow(OperationException::class, 'Only a factory owner');
});

test('an owner backports a proven prompt change into its blueprint as a draft, and project-specific changes are refused', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);
    $agent = hireOwner($meta, $dev, $owner);

    $developer = $dev->agents()->where('handle', 'developer')->firstOrFail();
    FactoryOperations::for($dev)->agentSettingsUpdate(Actor::human($owner), $developer, ['instructions' => 'Proven developer prompt.', 'reason' => 'Fewer rounds.']);
    FactoryOperations::for($dev)->checksUpdate(Actor::human($owner), ['test' => 'php artisan test']);
    $prompt = FactoryChange::query()->where('factory_id', $dev->id)->where('kind', 'prompt')->latest('id')->value('id');
    $checks = FactoryChange::query()->where('factory_id', $dev->id)->where('kind', 'checks')->latest('id')->value('id');

    expect(callTool('propose_backport', $agent, ['change_ids' => [$checks], 'reason' => 'x'])['error'])->toContain('belongs to this one project');

    $done = callTool('propose_backport', $agent, ['change_ids' => [$prompt], 'reason' => 'Rounds per run fell from 2.4 to 1.3 over 10 items.']);
    expect($done['blueprint'])->toBe('dev-team v2')->and($done['status'])->toBe('draft');

    $v2 = Blueprints::find('dev-team', 2);
    $member = collect($v2->body['members'])->firstWhere('name', 'Developer');
    $log = Blueprints::changes('dev-team')[0];
    expect($member['instructions'])->toBe('Proven developer prompt.')
        ->and($log['kind'])->toBe('backport')
        ->and($log['after']['source'])->toMatchArray(['factory' => 'Dev', 'changes' => [$prompt]])
        ->and(Blueprints::active('dev-team')->version)->toBe(1);

    // A change from another factory's log is not this owner's to backport.
    $other = devFactory($owner, name: 'Other');
    FactoryOperations::for($other)->agentSettingsUpdate(Actor::human($owner), $other->lead(), ['instructions' => 'Another prompt.']);
    $foreign = FactoryChange::query()->where('factory_id', $other->id)->latest('id')->value('id');
    expect(callTool('propose_backport', $agent, ['change_ids' => [$foreign], 'reason' => 'x'])['error'])->toContain('change log');
});

test('a person upgrades a running factory to a newer blueprint version, and an agent cannot', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);
    $ops = MetaFactory::for($meta);

    $members = Blueprints::find('dev-team')->body['members'];
    $members[] = ['name' => 'Docs writer', 'lane' => 'Writes the docs.'];
    $ops->blueprintChange(Actor::human($owner), 'dev-team', ['members' => $members], 'Add docs.');
    expect(fn () => $ops->upgrade(Actor::human($owner), $dev, 2))->toThrow(OperationException::class, 'draft');
    $ops->blueprintActivate(Actor::human($owner), 'dev-team', 2);

    expect(fn () => $ops->upgrade(Actor::agent($meta->lead()), $dev))->toThrow(OperationException::class, 'Only a person');
    expect($ops->factoryList()[0]['newer_blueprint'])->toBe(2);

    $result = $ops->upgrade(Actor::human($owner), $dev);
    expect($result)->toBe(['from' => 1, 'to' => 2, 'changed' => ['added Docs writer']])
        ->and($dev->refresh()->blueprint())->toBe(['key' => 'dev-team', 'version' => 2])
        ->and($dev->agents()->where('name', 'Docs writer')->exists())->toBeTrue()
        ->and(FactoryChange::query()->where('factory_id', $dev->id)->where('kind', 'blueprint_upgrade')->value('after'))->toBe(['blueprint' => 'dev-team v2'])
        ->and($ops->factoryList()[0]['newer_blueprint'])->toBeNull();

    expect(fn () => $ops->upgrade(Actor::human($owner), $dev))->toThrow(OperationException::class, 'Pick a newer version');
});

test('a mailbox message starts a conversation with the other lead, and its answer is read back', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);

    $sent = callTool('mailbox_send', $meta->lead(), ['factory' => $dev->uuid, 'message' => 'Save a note, then say what it says.']);
    $message = MailboxMessage::query()->findOrFail($sent['mailbox_id']);
    $conversation = $dev->conversations()->whereKey($message->conversation_id)->firstOrFail();

    expect($conversation->agent_id)->toBe($dev->lead()->id)
        ->and($conversation->started_by_user_id)->toBe($owner->id)
        ->and($conversation->turn_status)->toBe('thinking')
        ->and($conversation->pending_input)->toContain('Mailbox message from factory "Meta"')->toContain('carries no approval')
        ->and($dev->events()->where('kind', 'mailbox.received')->value('actor'))->toBe('agent:Lead');
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => $job->conversationId === $conversation->id && $job->userId === $owner->id);
    expect(callTool('mailbox_read', $meta->lead(), ['id' => $message->id])['status'])->toBe('answering');

    // The lead answered.
    $conversation->update(['turn_status' => 'idle']);
    DB::table('agent_conversation_messages')->insert(['id' => (string) Str::uuid7(), 'conversation_id' => $conversation->id, 'agent' => 'x', 'role' => 'assistant', 'content' => 'The note says hello.',
        'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
    $read = callTool('mailbox_read', $meta->lead(), ['id' => $message->id]);
    expect($read['status'])->toBe('answered')->and($read['answer'])->toBe('The note says hello.')
        ->and(callTool('mailbox_list', $dev->lead()->fresh(), [])['error'] ?? null)->toContain('not enabled');
});

test('the mailbox refuses a factory with no shared owner, and stops at its hourly limit', function () {
    Queue::fake([ReplyToConversation::class]);
    config(['factory.mailbox.max_per_hour' => 1]);
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);
    $theirs = devFactory(User::factory()->create(), name: 'Theirs');

    expect(callTool('mailbox_send', $meta->lead(), ['factory' => $theirs->uuid, 'message' => 'hi'])['error'])->toContain('shares no owner')
        ->and(callTool('mailbox_send', $meta->lead(), ['factory' => $meta->uuid, 'message' => 'hi'])['error'])->toContain('No other factory');

    callTool('mailbox_send', $meta->lead(), ['factory' => $dev->uuid, 'message' => 'one']);
    expect(callTool('mailbox_send', $meta->lead(), ['factory' => $dev->uuid, 'message' => 'two'])['error'])->toContain('in the last hour')
        ->and(MailboxMessage::query()->count())->toBe(1);
});

test('deleting a factory removes its mailbox messages both ways', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);
    callTool('mailbox_send', $meta->lead(), ['factory' => $dev->uuid, 'message' => 'hi']);

    $dev->delete();

    expect(MailboxMessage::query()->count())->toBe(0)->and(FactoryInstance::query()->whereKey($meta->id)->exists())->toBeTrue();
});

test('the meta-factory settings show its blueprints and factories, and only its owner activates a version', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $meta = metaFactory($owner);
    grant($meta->project, $member, 'member');
    devFactory($owner);
    MetaFactory::for($meta)->blueprintClone(Actor::agent(keeper($meta)), 'dev-team', 'notes-team', 'Notes team', reason: 'Notes.');

    $bundle = $this->actingAs($owner)->getJson("/factories/{$meta->uuid}/settings")->assertOk()->json('meta');
    expect(array_column($bundle['blueprints'], 'key'))->toBe(['dev-team', 'empty', 'meta', 'notes-team'])
        ->and(array_column($bundle['factories'], 'name'))->toBe(['Dev']);

    $this->actingAs($member)->post("/factories/{$meta->uuid}/blueprints/notes-team/1/activate")->assertForbidden();
    expect(Blueprints::active('notes-team'))->toBeNull();

    $this->actingAs($owner)->post("/factories/{$meta->uuid}/blueprints/notes-team/1/activate")->assertSessionHasNoErrors();
    expect(Blueprints::active('notes-team')->version)->toBe(1);
    $this->actingAs($owner)->get('/factories')->assertInertia(fn ($page) => $page->where('templates.1.key', 'notes-team')->has('templates', 2));

    $this->actingAs($owner)->post("/factories/{$meta->uuid}/blueprints/notes-team/1/retire")->assertSessionHasNoErrors();
    expect(Blueprints::active('notes-team'))->toBeNull();

    // An ordinary factory has no Blueprints list, and refuses the routes.
    $dev = FactoryInstance::query()->where('name', 'Dev')->firstOrFail();
    expect($this->actingAs($owner)->getJson("/factories/{$dev->uuid}/settings")->json('meta'))->toBeNull();
    $this->actingAs($owner)->post("/factories/{$dev->uuid}/blueprints/dev-team/1/retire")->assertSessionHasErrors('blueprint');
});

test('a person upgrades a factory from the meta-factory settings', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);
    $ops = MetaFactory::for($meta);
    $ops->blueprintChange(Actor::human($owner), 'dev-team', ['mission' => 'Develop it, better.'], 'Clearer.');
    $ops->blueprintActivate(Actor::human($owner), 'dev-team', 2);

    $this->actingAs($owner)->post("/factories/{$meta->uuid}/meta/factories/{$dev->uuid}/upgrade", ['version' => 2])->assertSessionHasNoErrors();
    expect($dev->refresh()->blueprint()['version'])->toBe(2);
});

test('the API lists blueprints and lets the meta-factory owner activate and upgrade', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $meta = metaFactory($owner);
    $dev = devFactory($owner);
    MetaFactory::for($meta)->blueprintChange(Actor::human($owner), 'dev-team', ['mission' => 'Better.'], 'Clearer.');

    Sanctum::actingAs($stranger, ['*']);
    $this->getJson('/api/v1/blueprints')->assertNotFound();
    $this->postJson('/api/v1/blueprints/dev-team/versions/2/activate')->assertNotFound();

    Sanctum::actingAs($owner, ['*']);
    $data = $this->getJson('/api/v1/blueprints')->assertOk()->json('data');
    expect(collect($data['blueprints'])->firstWhere('key', 'dev-team')['versions'][0])->toMatchArray(['version' => 2, 'status' => 'draft']);

    $this->postJson('/api/v1/blueprints/dev-team/versions/2/activate')->assertOk()->assertJsonPath('data.blueprint', 'dev-team v2');
    $this->postJson('/api/v1/blueprints/dev-team/versions/9/activate')->assertNotFound();
    $this->postJson("/api/v1/factories/{$dev->id}/upgrade")->assertOk()->assertJsonPath('data.to', 2);
    $this->postJson("/api/v1/factories/{$dev->id}/upgrade")->assertStatus(422);
});

test('the empty blueprint is a lead alone, and a factory needs no name', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $keeper = keeper($meta);

    $asked = callTool('spin_up_factory', $keeper, ['blueprint' => 'empty']);
    expect(Decision::query()->find($asked['decision_id'])->question)->toContain('"Empty factory" from Empty factory (empty v1)');
    sayYes($meta, $owner, $asked['decision_id']);
    $made = callTool('spin_up_factory', $keeper, ['blueprint' => 'empty']);

    $factory = FactoryInstance::query()->where('uuid', $made['factory']['uuid'])->firstOrFail();
    expect($factory->name)->toBe('Empty factory')
        ->and($factory->agents()->pluck('name')->all())->toBe(['Lead'])
        ->and($factory->stage())->toBe('empty')
        ->and($factory->blueprint())->toBe(['key' => 'empty', 'version' => 1]);

    // A person leaves the name out too; a second one gets a number.
    $this->actingAs($owner)->post("/projects/{$meta->project_id}/factories", ['template' => 'dev-team'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post("/projects/{$meta->project_id}/factories", ['template' => 'dev-team'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post("/projects/{$meta->project_id}/factories", [])->assertSessionHasNoErrors();
    expect(FactoryInstance::query()->where('project_id', $meta->project_id)->pluck('name')->all())->toContain('Dev team', 'Dev team 2', 'Empty factory');
    // The empty blueprint is not listed for a person: the dialog's own Empty factory gives the same.
    $this->actingAs($owner)->get('/factories')->assertInertia(fn ($page) => $page->where('templates', fn ($t) => ! collect($t)->contains('key', 'empty')));
});

test('the keeper captures a running factory as a blueprint, and a factory started from it gets the same team', function () {
    $owner = User::factory()->create();
    $meta = metaFactory($owner);
    $keeper = keeper($meta);
    $dev = devFactory($owner, name: 'Ruckus');
    $ops = FactoryOperations::for($dev);
    $tester = $dev->agents()->where('name', 'Tester')->firstOrFail();
    $ops->agentSettingsUpdate(Actor::human($owner), $tester, ['model' => 'haiku', 'reason' => 'Cheaper.']);
    $ops->agentDutySet(Actor::human($owner), $dev->lead(), 'none', 'The planner plans.');
    $read = ToolDefinition::query()->where('name', 'read_file')->value('id');
    $dev->lead()->tools()->syncWithoutDetaching([$read => ['enabled' => true]]);

    $captured = callTool('capture_factory', $keeper, ['factory' => 'Ruckus', 'key' => 'ruckus-team', 'name' => 'Ruckus team', 'reason' => 'Reuse the Ruckus team.']);
    expect($captured['blueprint'])->toBe('ruckus-team v1')->and($captured['status'])->toBe('draft')
        ->and($captured['members'])->toBe(['Developer', 'Tester', 'Reviewer']);

    $body = Blueprints::find('ruckus-team')->body;
    $members = collect($body['members'])->keyBy('name');
    expect($body['lead_duty'])->toBe('none')->and($body['lead_tools'])->toContain('read_file')
        ->and($members['Tester']['model'])->toBe('haiku')->and($members['Developer'])->not->toHaveKey('model')
        ->and($members['Developer']['tools'])->toContain('write_file')->not->toContain('read_file');

    // Activated and started: the same team, the tester on its own model, the lead keeping its reading tools.
    MetaFactory::for($meta)->blueprintActivate(Actor::human($owner), 'ruckus-team', 1);
    $copy = FactoryInstance::factory()->for($dev->project, 'project')->create(['name' => 'Copy']);
    $copy->createDefaultAgent();
    FactoryOperations::for($copy)->templateApply(Actor::human($owner), 'ruckus-team');
    $copy->refresh();
    $team = $copy->agents()->get()->keyBy('name');
    expect($team['Tester']->model)->toBe('haiku')->and($team['Developer']->model)->toBe($dev->agents()->where('name', 'Developer')->value('model'))
        ->and($copy->lead()->tools()->wherePivot('enabled', true)->where('name', 'read_file')->exists())->toBeTrue()
        ->and($copy->lead()->duty)->toBe('none');

    // A taken key, the meta-factory itself, an unknown member runtime, and an agent outside the meta-factory are refused.
    expect(callTool('capture_factory', $keeper, ['factory' => 'Ruckus', 'key' => 'ruckus-team', 'name' => 'Again', 'reason' => 'x'])['error'])->toContain('exists')
        ->and(callTool('capture_factory', $keeper, ['factory' => (string) $meta->id, 'key' => 'meta-copy', 'name' => 'x', 'reason' => 'x'])['error'])->toContain('No factory')
        ->and(fn () => Blueprints::validate(['runtime' => 'claude-cli', 'model' => 'sonnet', 'members' => [['name' => 'X', 'runtime' => 'nope']]]))->toThrow(OperationException::class, 'A runtime is one of');
    $dev->lead()->tools()->syncWithoutDetaching([ToolDefinition::query()->where('name', 'capture_factory')->value('id') => ['enabled' => true]]);
    expect(callTool('capture_factory', $dev->lead(), ['factory' => 'Ruckus', 'key' => 'x2', 'name' => 'x', 'reason' => 'x'])['error'])->toContain('Only the meta-factory');
});
