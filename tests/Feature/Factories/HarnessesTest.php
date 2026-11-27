<?php

use App\Jobs\ReplyToConversation;
use App\Models\ApprovalRequest;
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
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A meta-factory and a dev-team factory of $owner's in one project. */
function metaAndDev(User $owner): array
{
    $project = grant(Project::factory()->create(), $owner);
    $meta = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Meta']);
    $meta->createDefaultAgent();
    FactoryOperations::for($meta)->templateApply(Actor::human($owner), 'meta');
    $dev = FactoryInstance::factory()->for($project, 'project')->create(['name' => 'Dev']);
    $dev->createDefaultAgent();
    FactoryOperations::for($dev)->templateApply(Actor::human($owner), 'dev-team');

    return [$meta->refresh(), $dev->refresh(), $meta->agents()->where('name', 'Blueprint keeper')->firstOrFail()];
}

test('every tool belongs to a harness in the lineup, and every harness but the core has tools', function () {
    $groups = collect(ToolRegistry::all())->map(fn ($t) => $t->group())->unique()->values();

    expect(array_diff($groups->all(), array_keys(ToolRegistry::HARNESSES)))->toBe([])
        ->and(array_keys(array_filter(ToolRegistry::HARNESSES, fn ($h) => empty($h['core']))))->toEqualCanonicalizing($groups->all())
        ->and(collect(ToolRegistry::HARNESSES)->pluck('key')->unique()->count())->toBe(count(ToolRegistry::HARNESSES))
        ->and(ToolRegistry::find('mailbox_send')->group())->toBe('Factory mailbox')
        ->and(ToolRegistry::find('focus_ui')->group())->toBe('Factory control')
        ->and(ToolRegistry::find('team_withdraw')->group())->toBe('Team')
        ->and(ToolRegistry::find('agent_identity')->group())->toBe('Agent identity');
});

test('an agent withdraws its own pending question or approval, and nothing else', function () {
    $owner = User::factory()->create();
    [, $dev] = metaAndDev($owner);
    $lead = $dev->lead();
    $developer = $dev->agents()->where('name', 'Developer')->firstOrFail();

    $asked = callTool('ask_person', $lead, ['question' => 'Which branch?', 'options' => ['main', 'dev']]);
    expect(callTool('team_withdraw', $developer, ['question_id' => $asked['decision_id'], 'reason' => 'x'])['error'])->toContain('only your own')
        ->and(callTool('team_withdraw', $lead, ['reason' => 'x'])['error'])->toContain('Name one thing')
        ->and(callTool('team_withdraw', $lead, ['question_id' => $asked['decision_id'], 'reason' => 'Found it in the README.']))->toBe(['withdrawn' => "question {$asked['decision_id']}"])
        ->and(Decision::query()->find($asked['decision_id'])->status)->toBe('withdrawn')
        ->and(callTool('team_withdraw', $lead, ['question_id' => $asked['decision_id'], 'reason' => 'again'])['error'])->toContain('withdrawn already');

    // A person cannot withdraw: they dismiss.
    expect(fn () => FactoryOperations::for($dev)->withdraw(Actor::human($owner), $asked['decision_id'], null, 'x'))->toThrow(OperationException::class, 'Only an agent');

    $approval = ApprovalRequest::query()->create(['factory_id' => $dev->id, 'key' => 'k', 'summary' => 'Do it', 'status' => 'pending', 'expires_at' => now()->addHour(), 'requested_action' => ['tool' => 'bash', 'asked_by' => $lead->name]]);
    expect(callTool('team_withdraw', $developer, ['approval_id' => $approval->id, 'reason' => 'x'])['error'])->toContain('only your own')
        ->and(callTool('team_withdraw', $lead, ['approval_id' => $approval->id, 'reason' => 'Not needed.'])['withdrawn'])->toBe("approval {$approval->id}")
        ->and($approval->refresh()->status)->toBe('withdrawn');
});

test('an agent reads its identity and sets its own name', function () {
    $owner = User::factory()->create();
    [, $dev] = metaAndDev($owner);
    $developer = $dev->agents()->where('name', 'Developer')->firstOrFail();

    expect(callTool('agent_identity', $developer, []))->toMatchArray(['name' => 'Developer', 'handle' => 'developer', 'role' => 'member', 'factory' => 'Dev'])
        ->and(callTool('agent_identity', $developer, ['name' => 'Ada'])['name'])->toBe('Ada')
        ->and($developer->refresh()->name)->toBe('Ada');
});

test('factory_open opens a factory the meta-factory reaches on the person screen, and no other', function () {
    $owner = User::factory()->create();
    [$meta, $dev, $keeper] = metaAndDev($owner);
    $theirs = FactoryInstance::factory()->for(grant(Project::factory()->create(), User::factory()->create()), 'project')->create();

    $opened = callTool('factory_open', $meta->lead(), ['factory' => $dev->uuid]);
    expect($opened)->toMatchArray(['factory' => 'Dev', 'stage' => 'running'])->and($opened['url'])->toEndWith("/factories/{$dev->uuid}")
        ->and(callTool('factory_open', $keeper, ['factory' => $theirs->uuid])['error'])->toContain('No factory');

    $this->actingAs($owner)->get("/factories/{$meta->uuid}")->assertInertia(fn (Assert $page) => $page->where('focus.url', "/factories/{$dev->uuid}")->where('focus.query', null));
});

test('the keeper declines its own draft template change, and not one approved to build', function () {
    Queue::fake([ReplyToConversation::class]);
    $owner = User::factory()->create();
    [$meta, $dev, $keeper] = metaAndDev($owner);
    TemplateChanges::for($meta)->builderSet(Actor::human($owner), $dev);
    $ops = TemplateChanges::for($meta->refresh());
    $draft = $ops->request(Actor::agent($keeper), 'dev-team', 'Notes harness', 'Notes.', ['save_note']);
    $approved = $ops->request(Actor::agent($keeper), 'dev-team', 'Images harness', 'Images.', ['make_image']);
    $approved->workItem->update(['spec_status' => 'ready']);
    $keeper->unsetRelation('factoryInstance');

    $r = callTool('decline_template_change', $keeper, ['id' => $draft->id, 'reason' => 'Pages cover it.']);
    expect($r['template_change']['status'])->toBe('declined')
        ->and($draft->workItem->refresh()->status)->toBe('dismissed')
        ->and(callTool('decline_template_change', $keeper, ['id' => $approved->id, 'reason' => 'x'])['error'])->toContain('approved to build')
        ->and(TemplateChange::query()->find($approved->id)->status)->toBe('requested')
        ->and(MetaFactory::for($meta)->registry()['waiting_on_person']['approvals'])->toBe(0);
});
