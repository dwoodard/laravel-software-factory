<?php

use App\Jobs\ReplyToConversation;
use App\Models\Agent;
use App\Models\ChangeSet;
use App\Models\Decision;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\TemplateChange;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Operations\TemplateChanges;
use App\Support\Blueprints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A meta-factory and a dev-team builder factory in one project of $owner, with the builder chosen. */
function metaAndBuilder(User $owner): array
{
    $project = grant(Project::factory()->create(), $owner);
    $meta = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Meta']);
    $meta->createDefaultAgent();
    FactoryOperations::for($meta)->templateApply(Actor::human($owner), 'meta');
    $builder = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Builder']);
    $builder->createDefaultAgent();
    FactoryOperations::for($builder)->templateApply(Actor::human($owner), 'dev-team');
    TemplateChanges::for($meta->refresh())->builderSet(Actor::human($owner), $builder);

    return [$meta->refresh(), $builder->refresh(), $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail()];
}

/** A person decides the builder's change set for the change's work item, as the Review view does. */
function decideBuild(TemplateChange $change, User $owner, bool $accept): void
{
    $item = $change->workItem;
    $item->update(['status' => 'in_review']);
    $set = ChangeSet::query()->create(['workflow_run_id' => $item->runs()->create(['status' => 'completed'])->id, 'work_item_id' => $item->id, 'factory_id' => $item->factory_id, 'base_commit' => 'abc', 'branch' => 'factory/wi-'.$item->id, 'status' => 'pending_review']);
    FactoryOperations::for($item->factoryInstance)->changeSetDecide(Actor::human($owner), $set, $accept, $accept ? null : 'Wrong approach.', $accept ? null : 'wrong-approach');
}

test('only a person chooses the builder, and it must reach a factory with a coding pipeline', function () {
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);
    $ops = TemplateChanges::for($meta);

    expect($ops->builder()->id)->toBe($builder->id)
        ->and(fn () => $ops->builderSet(Actor::agent($keeper), null))->toThrow(OperationException::class, 'Only a person');

    $solo = FactoryInstance::factory()->for($meta->project, 'project')->create();
    $solo->createDefaultAgent();
    expect(fn () => $ops->builderSet(Actor::human($owner), $solo))->toThrow(OperationException::class, 'no developer');
    $theirs = FactoryInstance::factory()->for(grant(Project::factory()->create(), User::factory()->create()), 'project')->create();
    expect(fn () => $ops->builderSet(Actor::human($owner), $theirs))->toThrow(OperationException::class, 'No factory');
});

test('the keeper requests a capability: a work item in the builder, the builder lead asked for a spec, and the job at draft', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);

    $r = callTool('request_capability', $keeper, ['blueprint' => 'dev-team', 'title' => 'Notes harness', 'goal' => 'Agents save a short note, list notes, read and delete them.', 'tools' => ['save_note', 'list_notes', 'read_note', 'delete_note'], 'agents' => ['Lead', 'Developer']]);

    $change = TemplateChange::query()->findOrFail($r['template_change']['id']);
    $item = $change->workItem;
    expect($change->status)->toBe('requested')
        ->and($r['template_change']['step'])->toBe('draft')
        ->and($item->factory_id)->toBe($builder->id)
        ->and($item->title)->toBe('Template change: Notes harness')
        ->and($item->source)->toBe('agent')
        ->and($item->description)->toContain('PURPOSE')->toContain('TOOLS: save_note, list_notes, read_note, delete_note')->toContain('AGENTS: Lead, Developer')->toContain('REQUEST')->toContain('AGENTS.md')
        // The builder's lead is asked to draft the spec, through the mailbox.
        ->and($builder->conversations()->where('agent_id', $builder->lead()->id)->value('pending_input'))->toContain("Draft the spec for work item {$item->id}");
});

test('a capability request is refused for existing tools, unknown agents, bad names, a duplicate, or with no builder', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);
    $ask = fn (array $over) => callTool('request_capability', $keeper, $over + ['blueprint' => 'dev-team', 'title' => 'Notes', 'goal' => 'Notes.', 'tools' => ['save_note']]);

    expect($ask(['tools' => ['write_page']])['error'])->toContain('exist already')
        ->and($ask(['tools' => ['Save Note']])['error'])->toContain('snake_case')
        ->and($ask(['agents' => ['Nobody']])['error'])->toContain('has no agent Nobody');
    $ask([]);
    expect($ask([])['error'])->toContain('already open');

    TemplateChanges::for($meta)->builderSet(Actor::human($owner), null);
    $keeper->unsetRelation('factoryInstance');
    expect($ask(['title' => 'Other'])['error'])->toContain('No factory builds');
    expect(TemplateChange::query()->count())->toBe(1);
});

test('the job follows its work item through build and review, and lands only once accepted and its tools are on the server', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);
    // A tool that exists stands in for one the accepted change would add, once deployed.
    $ops = TemplateChanges::for($meta);
    $change = $ops->request(Actor::agent($keeper), 'dev-team', 'Notes harness', 'Notes.', ['save_note'], ['Developer']);

    expect(callTool('land_capability', $keeper, ['id' => $change->id])['error'])->toContain('Only an accepted change lands');

    decideBuild($change, $owner, true);
    $change->refresh();
    expect($change->status)->toBe('accepted')
        ->and(collect($change->steps)->pluck('step')->all())->toBe(['draft', 'review'])
        ->and($meta->events()->where('kind', 'template-change.accepted')->count())->toBe(1);

    // Accepted but not deployed: its tool is not on this server yet.
    expect(callTool('land_capability', $keeper, ['id' => $change->id])['error'])->toContain('Not on this server yet: save_note');

    // Deployed: the tool is registered. Stand it in with a tool that exists, as the deploy would add it.
    $change->update(['tools' => ['write_page']]);
    // Human near the loop: the first call asks the person and stops; the tool refuses while the question waits.
    $asked = callTool('land_capability', $keeper, ['id' => $change->id]);
    expect($asked['status'])->toBe('waiting')
        ->and(TemplateChanges::for($meta)->present($change->refresh()))->toMatchArray(['stage' => 'asked', 'waits_on_you' => true])
        ->and(Decision::query()->find($asked['decision_id'])->options)->toBe(['Yes', 'No'])
        ->and(callTool('land_capability', $keeper, ['id' => $change->id])['error'])->toContain("waits on the person's answer");

    // A no leaves it unlanded, with the answer in its record; the keeper asks again.
    FactoryOperations::for($meta)->decisionAnswer(Actor::human($owner), Decision::query()->findOrFail($asked['decision_id']), 'No');
    expect(callTool('land_capability', $keeper, ['id' => $change->id])['error'])->toContain('did not approve')
        ->and(collect($change->refresh()->steps)->last()['note'])->toBe('Not approved: No');
    $again = callTool('land_capability', $keeper, ['id' => $change->id]);
    FactoryOperations::for($meta)->decisionAnswer(Actor::human($owner), Decision::query()->findOrFail($again['decision_id']), 'Yes');
    expect(TemplateChanges::for($meta)->present($change->refresh())['stage'])->toBe('approved');

    $landed = callTool('land_capability', $keeper, ['id' => $change->id]);
    expect($landed['template_change'])->toMatchArray(['status' => 'landed', 'blueprint_version' => 2, 'step' => 'land']);

    $developer = collect(Blueprints::find('dev-team', 2)->body['members'])->firstWhere('name', 'Developer');
    $tester = collect(Blueprints::find('dev-team', 2)->body['members'])->firstWhere('name', 'Tester');
    expect($developer['tools'])->toContain('write_page')->and($tester['tools'])->not->toContain('write_page')
        ->and(Blueprints::find('dev-team', 2)->status)->toBe('draft')
        ->and(Blueprints::changes('dev-team')[0]['after']['source'])->toMatchArray(['template_change' => $change->id]);

    // A person activates the version, and the job is done.
    MetaFactory::for($meta)->blueprintActivate(Actor::human($owner), 'dev-team', 2);
    expect($change->refresh()->status)->toBe('activated')
        ->and(collect($change->steps)->pluck('step')->all())->toBe(['draft', 'review', 'ask', 'ask', 'ask', 'land', 'activate'])
        ->and(TemplateChanges::for($meta)->present($change)['stage'])->toBe('promoted');
});

test('a rejected change ends the job, and only a person abandons one', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);
    $ops = TemplateChanges::for($meta);
    $change = $ops->request(Actor::agent($keeper), 'dev-team', 'Notes harness', 'Notes.', ['save_note']);

    decideBuild($change, $owner, false);
    expect($change->refresh()->status)->toBe('rejected')
        ->and(collect($change->steps)->last()['note'])->toContain('Wrong approach');

    $other = $ops->request(Actor::agent($keeper), 'dev-team', 'Images harness', 'Images.', ['make_image']);
    expect(fn () => $ops->abandon(Actor::agent($keeper), $other->id))->toThrow(OperationException::class, 'Only a person');
    $ops->abandon(Actor::human($owner), $other->id, 'Not now.');
    expect($other->refresh()->status)->toBe('abandoned')
        ->and(fn () => $ops->abandon(Actor::human($owner), $other->id))->toThrow(OperationException::class, 'abandoned already');
});

test('deleting the builder keeps the job in the meta-factory without the link, and deleting the meta-factory removes it', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);
    $change = TemplateChanges::for($meta)->request(Actor::agent($keeper), 'dev-team', 'Notes harness', 'Notes.', ['save_note']);

    $builder->delete();
    expect($change->refresh()->builder_factory_id)->toBeNull()
        ->and(TemplateChanges::for($meta)->list()[0]['status'])->toBe('abandoned');

    $meta->delete();
    expect(TemplateChange::query()->count())->toBe(0);
});

test('list_template_changes shows the step and what comes next', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);
    TemplateChanges::for($meta)->request(Actor::agent($keeper), 'dev-team', 'Notes harness', 'Notes.', ['save_note']);

    $list = callTool('list_template_changes', $keeper, ['blueprint' => 'dev-team'])['template_changes'];
    expect($list)->toHaveCount(1)
        ->and($list[0])->toMatchArray(['step' => 'draft', 'status' => 'requested', 'builder' => ['name' => 'Builder', 'uuid' => $builder->uuid]])
        ->and($list[0]['next'])->toContain('approves the spec')
        ->and(callTool('list_template_changes', $keeper, ['blueprint' => 'meta'])['template_changes'])->toBe([])
        // A member that is not the keeper has no such tool.
        ->and(callTool('list_template_changes', $meta->lead(), [])['error'])->toContain('not enabled');
    expect(Agent::query()->whereKey($keeper->id)->exists())->toBeTrue();
});

test('the top bar shows the job in progress, and a landed change reads as a new harness in the changelog', function () {
    Queue::fake([ReplyToConversation::class]);
    Storage::fake('local');
    $owner = User::factory()->create();
    [$meta, $builder, $keeper] = metaAndBuilder($owner);
    $change = TemplateChanges::for($meta)->request(Actor::agent($keeper), 'dev-team', 'Notes harness', 'Notes.', ['save_note'], ['Developer']);

    $this->actingAs($owner)->get("/factories/{$meta->uuid}")->assertInertia(fn ($page) => $page
        ->where('runningJob.name', 'Change a template')->where('runningJob.detail', "CH-{$change->id} Notes harness: requested")->where('runningJob.blueprint', 'dev-team'));
    expect(MetaFactory::for($meta)->blueprintList()[0]['state'])->toBe('building');

    decideBuild($change, $owner, true);
    Storage::disk('local')->put('test-patches/ch.patch', "From abc\nSubject: notes\n\ndiff --git a/app/Notes.php b/app/Notes.php\n--- a/app/Notes.php\n+++ b/app/Notes.php\n@@ -1 +1,2 @@\n-old\n+new\n+more\ndiff --git a/docs/cli.md b/docs/cli.md\n--- a/docs/cli.md\n+++ b/docs/cli.md\n@@ -0,0 +1 @@\n+factory notes\n");
    ChangeSet::query()->where('work_item_id', $change->work_item_id)->update(['commit' => str_repeat('a', 40), 'files_changed' => 13, 'insertions' => 1135, 'deletions' => 2, 'patch_path' => 'test-patches/ch.patch',
        'files' => json_encode([['path' => 'app/Notes.php', 'insertions' => 2, 'deletions' => 1], ['path' => 'docs/cli.md', 'insertions' => 1, 'deletions' => 0]])]);
    $change->update(['tools' => ['write_page']]);
    $asked = callTool('land_capability', $keeper, ['id' => $change->id]);
    // The question shows where the person is: above the message box, and on the change in the blueprint's changelog.
    $this->actingAs($owner)->get("/factories/{$meta->uuid}")->assertInertia(fn ($page) => $page->where('decisions.0.question', fn ($q) => str_starts_with($q, "Approve CH-{$change->id}: land Notes harness")));
    expect(MetaFactory::for($meta)->blueprintDetail('dev-team')['template_changes'][0]['decision'])->toMatchArray(['id' => $asked['decision_id'], 'status' => 'pending', 'options' => ['Yes', 'No']]);
    FactoryOperations::for($meta)->decisionAnswer(Actor::human($owner), Decision::query()->findOrFail($asked['decision_id']), 'Yes');
    TemplateChanges::for($meta)->land(Actor::agent($keeper), $change->id);

    $entry = MetaFactory::for($meta)->blueprintDetail('dev-team', 2)['changes'][0];
    expect($entry['heading'])->toBe('New harness')
        ->and($entry['harness'])->toMatchArray(['title' => 'Notes harness', 'tools' => ['write_page'], 'agents' => ['Developer'], 'commit' => 'aaaaaaa', 'files_changed' => 13, 'insertions' => 1135, 'review' => "/factories/{$builder->uuid}?item={$change->work_item_id}"])
        // Each file opens to its own diff, from the stored patch.
        ->and($entry['harness']['files'][0])->toMatchArray(['path' => 'app/Notes.php', 'insertions' => 2, 'deletions' => 1])
        ->and($entry['harness']['files'][0]['diff'])->toContain('+new')->not->toContain('factory notes')
        ->and($entry['harness']['files'][1]['diff'])->toContain('+factory notes')
        ->and(MetaFactory::for($meta)->blueprintDetail('dev-team', 1)['changes'][1]['explains'])->toContain('seeded from the template')
        ->and(MetaFactory::for($meta)->blueprintList()[0]['state'])->toBe('draft waiting');
});
