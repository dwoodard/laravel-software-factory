<?php

use App\Agents\FactoryAgent;
use App\Jobs\ReplyToConversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\SpecFeedback;
use App\Models\ToolCall;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Services\TrialReport;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

/** @return array{0: User, 1: FactoryInstance, 2: WorkItem} an owner, their factory with checks and a workspace, and a work item */
function specFactory(array $checks = ['test' => 'test -f app/Greeter.php', 'test-filter' => 'grep -rq {arg} app']): array
{
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent();
    Workspace::for($factory->project)->sync(sourceRepo('specs'));
    $checks && FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), $checks);

    return [$owner, $factory, FactoryOperations::for($factory)->workItemCreate(Actor::human($owner), ['title' => 'Greet politely'])];
}

function goodSpec(array $criteria = []): array
{
    return ['goal' => 'The greeter says hello politely.', 'scope' => ['in' => ['app/Greeter.php'], 'out' => ['migrations']], 'criteria' => $criteria ?: [
        ['text' => 'The test suite passes', 'kind' => 'check', 'check_name' => 'test'],
        ['text' => 'A test names the greeting', 'kind' => 'check', 'check_name' => 'test-filter', 'check_arg' => 'hello'],
        ['text' => 'The greeter was read', 'kind' => 'evidence', 'files' => ['./app/Greeter.php']],
        ['text' => 'The wording is polite', 'kind' => 'review'],
    ]];
}

test('an agent drafts a spec, which stays a draft until a person approves it', function () {
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);

    $ops->specDraft(Actor::agent($factory->lead()), $item, goodSpec());
    expect($item->refresh())->spec_status->toBe('draft')->goal->toBe('The greeter says hello politely.')
        ->and($item->scope)->toBe(['in' => ['app/Greeter.php'], 'out' => ['migrations']])
        ->and($item->criteria()->pluck('kind')->all())->toBe(['check', 'check', 'evidence', 'review'])
        ->and($item->criteria()->where('kind', 'evidence')->first()->files)->toBe(['app/Greeter.php']);

    expect(fn () => $ops->specApprove(Actor::agent($factory->lead()), $item))->toThrow(OperationException::class, 'Only a person');
    expect($item->refresh()->spec_status)->toBe('draft');

    $ops->specApprove(Actor::human($owner), $item);
    expect($item->refresh())->spec_status->toBe('ready')->spec_approved_by_user_id->toBe($owner->id)
        ->and($factory->events()->whereIn('kind', ['spec.drafted', 'spec.approved'])->count())->toBe(2);

    // Redrafting an approved spec takes the approval away.
    $ops->specDraft(Actor::agent($factory->lead()), $item, goodSpec());
    expect($item->refresh())->spec_status->toBe('draft')->spec_approved_by_user_id->toBeNull();
});

test('a spec is refused when its criteria could not be graded', function (array $criteria, string $message) {
    [, $factory, $item] = specFactory();

    expect(fn () => FactoryOperations::for($factory)->specDraft(Actor::human(User::factory()->create()), $item, goodSpec($criteria)))->toThrow(OperationException::class, $message);
    expect($item->refresh()->spec_status)->toBe('none');
})->with([
    'unknown check' => [[['text' => 'Deploys', 'kind' => 'check', 'check_name' => 'deploy']], 'does not have'],
    'no check when the project has some' => [[['text' => 'Looks good', 'kind' => 'review']], 'at least one criterion must be a check'],
    'unsafe check argument' => [[['text' => 'x', 'kind' => 'check', 'check_name' => 'test-filter', 'check_arg' => '$(id)']], 'one word'],
    'missing check argument' => [[['text' => 'x', 'kind' => 'check', 'check_name' => 'test-filter']], 'needs an argument'],
    'evidence outside the project' => [[['text' => 'x', 'kind' => 'check', 'check_name' => 'test'], ['text' => 'y', 'kind' => 'evidence', 'files' => ['../etc/passwd']]], 'inside the project'],
    'unknown kind' => [[['text' => 'x', 'kind' => 'vibes']], 'check, review or evidence'],
    'too many' => [array_fill(0, 11, ['text' => 'x', 'kind' => 'check', 'check_name' => 'test']), '1 to 10'],
]);

test('without project checks a spec needs no check criterion', function () {
    [, $factory, $item] = specFactory([]);

    FactoryOperations::for($factory)->specDraft(Actor::agent($factory->lead()), $item, goodSpec([['text' => 'Reads well', 'kind' => 'review']]));

    expect($item->refresh()->spec_status)->toBe('draft');
});

test('reopening sends an approved spec back to draft and clears its results, and only a person may', function () {
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);
    $ops->specDraft(Actor::human($owner), $item, goodSpec());
    $ops->specApprove(Actor::human($owner), $item);
    $item->criteria()->update(['status' => 'pass', 'detail' => 'ok', 'evaluated_at' => now()]);

    expect(fn () => $ops->specReopen(Actor::agent($factory->lead()), $item))->toThrow(OperationException::class, 'Only a person');

    $ops->specReopen(Actor::human($owner), $item);
    expect($item->refresh()->spec_status)->toBe('draft')
        ->and($item->criteria()->pluck('status')->unique()->all())->toBe(['unknown'])
        ->and($item->criteria()->whereNotNull('evaluated_at')->count())->toBe(0);
});

test('a run is graded by running its checks and reading its tool calls, and review criteria are left to judge', function () {
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);
    $ops->specDraft(Actor::human($owner), $item, goodSpec([
        ['text' => 'The greeter exists', 'kind' => 'check', 'check_name' => 'test'],
        ['text' => 'Nothing says goodbye', 'kind' => 'check', 'check_name' => 'test-filter', 'check_arg' => 'goodbye'],
        ['text' => 'The greeter was read', 'kind' => 'evidence', 'files' => ['app/Greeter.php']],
        ['text' => 'The guide was read', 'kind' => 'evidence', 'files' => ['docs/guide/intro.md']],
        ['text' => 'Polite', 'kind' => 'review'],
    ]));
    $run = $item->runs()->create(['agent_id' => $factory->lead()->id, 'status' => 'running']);
    $step = $run->steps()->create(['step_key' => 'ai', 'type' => 'ai']);
    ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $factory->lead()->id, 'step_run_id' => $step->id, 'tool' => 'read_file', 'status' => 'completed', 'input' => ['files' => [['path' => 'app/Greeter.php']]]]);
    WorkingCopy::for($factory)->exists() || WorkingCopy::for($factory)->run('true');

    expect($ops->criteriaEvaluate($item, $run))->toBe(['passed' => 2, 'failed' => 2, 'unknown' => 1]);

    $byText = $item->criteria()->get()->keyBy('text');
    expect($byText['The greeter exists']->status)->toBe('pass')->and($byText['The greeter exists']->detail)->toStartWith('exit 0')
        ->and($byText['Nothing says goodbye']->status)->toBe('fail')->and($byText['Nothing says goodbye']->detail)->toStartWith('exit 1')
        ->and($byText['The greeter was read']->status)->toBe('pass')
        ->and($byText['The guide was read']->detail)->toContain('docs/guide/intro.md')
        ->and($byText['Polite']->status)->toBe('unknown');
});

test('a review criterion is judged by a person or an agent with a reason, and nothing else is', function () {
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);
    $ops->specDraft(Actor::human($owner), $item, goodSpec());
    $review = $item->criteria()->where('kind', 'review')->first();
    $check = $item->criteria()->where('kind', 'check')->first();

    $ops->criterionJudge(Actor::agent($factory->lead()), $review, false, 'It says "yo".');
    expect($review->refresh())->status->toBe('fail')->detail->toBe('It says "yo".');

    expect(fn () => $ops->criterionJudge(Actor::human($owner), $check, true, 'Trust me'))->toThrow(OperationException::class, 'Only a review criterion')
        ->and(fn () => $ops->criterionJudge(Actor::human($owner), $review, true, ' '))->toThrow(OperationException::class, 'reason')
        ->and(fn () => $ops->criterionJudge(Actor::system(), $review, true, 'x'))->toThrow(OperationException::class, 'person or the reviewer');
    expect($check->refresh()->status)->toBe('unknown');
});

test('a work item of another factory is refused', function () {
    [$owner, $factory] = specFactory();
    [, , $other] = specFactory();

    expect(fn () => FactoryOperations::for($factory)->specDraft(Actor::human($owner), $other, goodSpec()))->toThrow(OperationException::class, 'No such work item');
});

test('a new lead can draft specs and every agent can read a work item, while judging stays off until switched on', function () {
    [$owner, $factory] = specFactory();
    $lead = $factory->lead();
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Ada']);
    $enabled = fn ($agent) => $agent->tools()->wherePivot('enabled', true)->pluck('name')->all();

    expect($enabled($lead))->toContain('draft_spec', 'get_work_item')->not->toContain('judge_criterion')
        ->and($enabled($member))->toContain('get_work_item')->not->toContain('draft_spec', 'judge_criterion');
});

test('the lead drafts a spec with its tool, and reads it back with get_work_item', function () {
    [, $factory, $item] = specFactory();
    $lead = $factory->lead();

    $drafted = callTool('draft_spec', $lead, ['work_item_id' => $item->id] + goodSpec());
    expect($drafted['work_item']['spec_status'])->toBe('draft')->and($drafted['work_item']['criteria'])->toHaveCount(4);

    $read = callTool('get_work_item', $lead, ['id' => $item->id]);
    expect($read['project_checks'])->toBe(['test' => 'test -f app/Greeter.php', 'test-filter' => 'grep -rq {arg} app']);
    expect($read['work_item'])->goal->toBe('The greeter says hello politely.')->spec_status->toBe('draft')
        ->and($read['work_item']['criteria'][1])->toMatchArray(['kind' => 'check', 'check_name' => 'test-filter', 'check_arg' => 'hello', 'status' => 'unknown']);

    expect(callTool('draft_spec', $lead, ['work_item_id' => $item->id] + goodSpec([['text' => 'x', 'kind' => 'check', 'check_name' => 'deploy']]))['error'])->toContain('does not have');
    expect(callTool('get_work_item', $lead, ['id' => 999999])['error'])->toContain('No such work item');
});

test('an agent creates a work item with a spec as a draft, and a spec that does not hold creates nothing', function () {
    [, $factory] = specFactory();
    $lead = $factory->lead();

    $made = callTool('create_work_item', $lead, ['title' => 'Polite greeter'] + goodSpec());
    $item = WorkItem::find($made['work_item']['id']);
    expect($made['work_item']['spec_status'])->toBe('draft')->and($item->source)->toBe('agent')->and($item->criteria()->count())->toBe(4);

    $count = WorkItem::count();
    expect(callTool('create_work_item', $lead, ['title' => 'Broken'] + goodSpec([['text' => 'x', 'kind' => 'review']]))['error'])->toContain('must be a check')
        ->and(WorkItem::count())->toBe($count);
});

test('a reviewer with judge_criterion judges a review criterion of its own factory only', function () {
    [$owner, $factory, $item] = specFactory();
    FactoryOperations::for($factory)->specDraft(Actor::human($owner), $item, goodSpec());
    $lead = $factory->lead();
    $review = $item->criteria()->where('kind', 'review')->first();

    expect(callTool('judge_criterion', $lead, ['criterion_id' => $review->id, 'pass' => true, 'reason' => 'Polite.'])['error'])->toContain('not enabled');

    $lead->tools()->attach(ToolDefinition::where('name', 'judge_criterion')->value('id'), ['enabled' => true]);
    expect(callTool('judge_criterion', $lead, ['criterion_id' => $review->id, 'pass' => true, 'reason' => 'It says "Good morning".'])['criterion']['status'])->toBe('pass');

    [, , $other] = specFactory();
    FactoryOperations::for($other->factoryInstance)->specDraft(Actor::human(User::factory()->create()), $other, goodSpec());
    expect(callTool('judge_criterion', $lead, ['criterion_id' => $other->criteria()->where('kind', 'review')->value('id'), 'pass' => true, 'reason' => 'x'])['error'])->toContain('No such criterion');
});

test('a work item records where it came from', function () {
    [$owner, $factory] = specFactory();
    $ops = FactoryOperations::for($factory);

    expect($ops->workItemCreate(Actor::human($owner), ['title' => 'a'])->source)->toBe('person')
        ->and($ops->workItemCreate(Actor::human($owner), ['title' => 'b', 'source' => 'cli'])->source)->toBe('cli')
        ->and($ops->workItemCreate(Actor::agent($factory->lead()), ['title' => 'c', 'source' => 'person'])->source)->toBe('agent');
});

test('an agent that can draft specs is told how, and one that cannot is not', function () {
    [$owner, $factory] = specFactory();
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Ada']);
    $keys = fn ($agent) => array_column(FactoryAgent::sections($agent), 'key');

    expect($keys($factory->lead()))->toContain('spec')->and($keys($member))->not->toContain('spec')
        ->and((new FactoryAgent($factory->lead()))->instructions())->toContain('## Writing a spec')->toContain('Never invent a requirement');
});

test('the API reads a spec for members and lets only the owner write, approve and reopen it', function () {
    [$owner, $factory, $item] = specFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $url = "/api/v1/work-items/{$item->id}/spec";

    Sanctum::actingAs($member, ['*']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.spec_status', 'none');
    $this->putJson($url, goodSpec())->assertForbidden();

    Sanctum::actingAs($owner, ['*']);
    $this->putJson($url, goodSpec())->assertOk()->assertJsonPath('data.spec_status', 'draft')->assertJsonCount(4, 'data.criteria');
    $this->putJson($url, goodSpec([['text' => 'x', 'kind' => 'review']]))->assertUnprocessable()->assertJsonValidationErrors('spec');

    Sanctum::actingAs($member, ['*']);
    $this->postJson("{$url}/approve")->assertForbidden();

    Sanctum::actingAs($owner, ['*']);
    $this->postJson("{$url}/approve")->assertOk()->assertJsonPath('data.spec_status', 'ready')->assertJsonPath('data.spec_approved_by', $owner->name);
    $this->postJson("{$url}/approve")->assertUnprocessable();
    $this->postJson("{$url}/reopen")->assertOk()->assertJsonPath('data.spec_status', 'draft');

    Sanctum::actingAs(User::factory()->create(), ['*']);
    $this->getJson($url)->assertNotFound();
    $this->getJson("/api/v1/work-items/{$item->id}abc/spec")->assertNotFound();
});

test('the work item pane shows the spec, and only the owner edits, approves and reopens it there', function () {
    [$owner, $factory, $item] = specFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $base = "/factories/{$factory->uuid}/work-items/{$item->id}/spec";

    $this->actingAs($owner)->put($base, goodSpec())->assertSessionHasNoErrors();
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$item->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedItem.spec.status', 'draft')->where('selectedItem.spec.checks', ['test', 'test-filter'])
        ->has('selectedItem.spec.criteria', 4)->where('selectedItem.spec.criteria.1.check_arg', 'hello'));

    $this->actingAs($member)->post("{$base}/approve")->assertForbidden();
    $this->actingAs($owner)->put($base, goodSpec([['text' => 'x', 'kind' => 'review']]))->assertSessionHasErrors('spec');
    $this->actingAs($owner)->post("{$base}/approve")->assertSessionHasNoErrors();
    expect($item->refresh()->spec_status)->toBe('ready');
    $this->actingAs($owner)->post("{$base}/reopen")->assertSessionHasNoErrors();
    expect($item->refresh()->spec_status)->toBe('draft');
});

test('a person who changes the lead\'s draft leaves a record of what changed and why, and their own drafts leave none', function () {
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);
    $ops->specDraft(Actor::agent($factory->lead()), $item, goodSpec());

    $trimmed = goodSpec();
    unset($trimmed['criteria'][0]);
    $trimmed['criteria'] = array_values($trimmed['criteria']);
    $trimmed['criteria'][2]['text'] = 'The wording is polite and short';
    $ops->specDraft(Actor::human($owner), $item, $trimmed, '  The pipeline already runs the suite.  ');

    $feedback = $item->specFeedback()->sole();
    expect($feedback)->kind->toBe('edit')->note->toBe('The pipeline already runs the suite.')->user_id->toBe($owner->id)
        ->and($feedback->diff())->toMatchArray(['removed' => ['The test suite passes', 'The wording is polite'], 'added' => ['The wording is polite and short'], 'changed' => [], 'goal_changed' => false])
        ->and($item->refresh()->spec_edited)->toBeTrue();

    // Saving the same spec again changes nothing, so it records nothing. A spec the person wrote from the start records nothing either.
    $ops->specDraft(Actor::human($owner), $item, $trimmed);
    $own = $ops->workItemCreate(Actor::human($owner), ['title' => 'Mine']);
    $ops->specDraft(Actor::human($owner), $own, goodSpec());
    $ops->specDraft(Actor::human($owner), $own, $trimmed, 'changed my mind');
    expect(SpecFeedback::query()->count())->toBe(1);
});

test('a person sends the lead\'s draft back with a note, the lead is asked to redraft, and its new draft ends the send-back', function () {
    Queue::fake();
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);
    $ops->specDraft(Actor::agent($factory->lead()), $item, goodSpec());

    $ops->specSendBack(Actor::human($owner), $item, 'Drop the whole-suite criterion: the pipeline runs it anyway.');

    expect($item->refresh()->spec_sent_back_at)->not->toBeNull()->and($item->spec_status)->toBe('draft')
        ->and($item->specFeedback()->sole())->kind->toBe('send_back')->note->toBe('Drop the whole-suite criterion: the pipeline runs it anyway.')
        ->and(data_get($item->specFeedback()->sole()->before, 'criteria.0.text'))->toBe('The test suite passes');
    Queue::assertPushed(ReplyToConversation::class, fn (ReplyToConversation $job) => str_contains($job->message, "Redraft the spec for work item {$item->id} with draft_spec")
        && str_contains($job->message, 'Drop the whole-suite criterion') && str_contains($job->message, '1. The test suite passes'));

    $ops->specDraft(Actor::agent($factory->lead()), $item, goodSpec(array_slice(goodSpec()['criteria'], 1)));
    expect($item->refresh()->spec_sent_back_at)->toBeNull()->and($item->specFeedback()->count())->toBe(1);
});

test('only a person sends back a spec, only a draft, and only with a note', function () {
    Queue::fake();
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);
    $refused = function (Closure $send, string $message) {
        try {
            $send();
        } catch (OperationException $e) {
            return expect($e->getMessage())->toContain($message);
        }
        throw new RuntimeException('Not refused');
    };

    $refused(fn () => $ops->specSendBack(Actor::human($owner), $item, 'Too broad.'), 'no spec');
    $ops->specDraft(Actor::agent($factory->lead()), $item, goodSpec());
    $refused(fn () => $ops->specSendBack(Actor::agent($factory->lead()), $item, 'Too broad.'), 'Only a person');
    $refused(fn () => $ops->specSendBack(Actor::human($owner), $item, ' x '), 'Say what the lead should change');
    $ops->specApprove(Actor::human($owner), $item);
    $refused(fn () => $ops->specSendBack(Actor::human($owner), $item, 'Too broad.'), 'Reopen it first');

    expect(SpecFeedback::query()->count())->toBe(0)->and($item->refresh()->spec_sent_back_at)->toBeNull();
    Queue::assertNotPushed(ReplyToConversation::class);
});

test('the pane shows a spec\'s history, the owner sends it back there and through the API, and a member cannot', function () {
    Queue::fake();
    [$owner, $factory, $item] = specFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    FactoryOperations::for($factory)->specDraft(Actor::agent($factory->lead()), $item, goodSpec());
    $base = "/factories/{$factory->uuid}/work-items/{$item->id}/spec";

    $this->actingAs($member)->post("{$base}/send-back", ['note' => 'Too broad.'])->assertForbidden();
    $this->actingAs($owner)->post("{$base}/send-back", ['note' => 'Too broad.'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$item->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedItem.spec.drafted_by', 'agent')->whereNot('selectedItem.spec.sent_back_at', null)
        ->has('selectedItem.spec.feedback', 1)->where('selectedItem.spec.feedback.0.kind', 'send_back')->where('selectedItem.spec.feedback.0.note', 'Too broad.')
        ->where('selectedItem.spec.feedback.0.by', $owner->name));

    $url = "/api/v1/work-items/{$item->id}/spec";
    Sanctum::actingAs($member, ['*']);
    $this->postJson("{$url}/send-back", ['note' => 'Again.'])->assertForbidden();
    Sanctum::actingAs($owner, ['*']);
    $this->postJson("{$url}/send-back", ['note' => ''])->assertUnprocessable();
    $this->postJson("{$url}/send-back", ['note' => 'Still too broad.'])->assertOk()->assertJsonPath('data.spec_status', 'draft');
    expect($item->specFeedback()->count())->toBe(2);

    // A factory's feedback goes with it (L10).
    $factory->delete();
    expect(SpecFeedback::query()->count())->toBe(0);
});

test('the trial report lists what the person changed in the lead\'s specs and why, and leaves the section out when there was nothing', function () {
    Queue::fake();
    [$owner, $factory, $item] = specFactory();
    $ops = FactoryOperations::for($factory);
    expect(TrialReport::specFeedback($factory, now()->subDay(), now()->addDay()))->toBe('');

    $ops->specDraft(Actor::agent($factory->lead()), $item, goodSpec());
    $ops->specDraft(Actor::human($owner), $item, goodSpec(array_slice(goodSpec()['criteria'], 1)), 'The pipeline runs the suite.');
    $ops->specSendBack(Actor::human($owner), $item, 'Do not name the test.');

    $section = TrialReport::specFeedback($factory, now()->subDay(), now()->addDay());
    expect($section)->toContain('1 edits and 1 send-backs')
        ->toContain("#{$item->id} Greet politely: removed \"The test suite passes\". Why: The pipeline runs the suite.")
        ->toContain('sent back. Why: Do not name the test.');
    $this->artisan('factory:trial-report', ['factory' => $factory->id, '--from' => now()->subDay()->toDateString()])->expectsOutputToContain('## Spec feedback')->assertSuccessful();
});
