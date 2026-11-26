<?php

use App\Models\ApprovalRequest;
use App\Models\ChangeSet;
use App\Models\Decision;
use App\Models\FactoryInstance;
use App\Models\SpecFeedback;
use App\Models\StepRun;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\SpeedReport;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A run of $item with one step, and the change set it made, ready at $ready and decided at $decided. */
function speedRun(WorkItem $item, CarbonInterface $ready, ?CarbonInterface $decided, string $status): StepRun
{
    $run = WorkflowRun::factory()->for($item, 'workItem')->create(['status' => 'completed']);
    ChangeSet::query()->create([
        'factory_id' => $item->factory_id, 'work_item_id' => $item->id, 'workflow_run_id' => $run->id, 'base_commit' => str_repeat('a', 40),
        'branch' => "factory/wi-{$item->id}-r{$run->id}", 'status' => $status, 'decided_at' => $decided, 'created_at' => $ready, 'updated_at' => $ready,
    ]);

    return StepRun::factory()->for($run, 'workflowRun')->create();
}

function speedOf(FactoryInstance $factory): array
{
    return app(SpeedReport::class)->measure($factory, now()->subDays(13)->startOfDay(), now()->endOfDay());
}

test('an accepted item is split into the time it waited on a person at each gate and the rest', function () {
    $factory = teamFactory(User::factory()->create());
    $t = Carbon::parse('2026-11-20 09:00:00');
    $this->travelTo($t->copy()->addDays(2));
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create([
        'title' => 'Fix the login', 'status' => 'completed', 'outcome' => 'accepted', 'outcome_at' => $t->copy()->addMinutes(380), 'created_at' => $t,
        'spec_drafted_at' => $t->copy()->addMinutes(10), 'spec_approved_at' => $t->copy()->addMinutes(70),
    ]);
    SpecFeedback::query()->create(['factory_id' => $factory->id, 'work_item_id' => $item->id, 'kind' => 'send_back', 'note' => 'Name the check', 'created_at' => $t]);
    SpecFeedback::query()->create(['factory_id' => $factory->id, 'work_item_id' => $item->id, 'kind' => 'edit', 'created_at' => $t]);

    $first = speedRun($item, $t->copy()->addMinutes(240), $t->copy()->addMinutes(300), 'rejected');
    speedRun($item, $t->copy()->addMinutes(360), $t->copy()->addMinutes(380), 'accepted');
    Decision::query()->create(['factory_id' => $factory->id, 'workflow_run_id' => $first->workflow_run_id, 'question' => 'Which table?', 'status' => 'answered',
        'created_at' => $t->copy()->addMinutes(120), 'answered_at' => $t->copy()->addMinutes(150)]);
    ApprovalRequest::query()->create(['factory_id' => $factory->id, 'step_run_id' => $first->id, 'key' => 'k', 'status' => 'approved',
        'created_at' => $t->copy()->addMinutes(180), 'decided_at' => $t->copy()->addMinutes(195)]);

    $report = speedOf($factory);

    expect($report['items'])->toHaveCount(1)->and($report['items'][0])->toMatchArray([
        'id' => $item->id, 'total' => 380 * 60, 'person' => 185 * 60, 'other' => 195 * 60, 'rejections' => 1, 'send_backs' => 1,
    ])->and($report['items'][0]['waits'])->toEqual(['spec' => 3600, 'question' => 1800, 'approval' => 900, 'review' => 80 * 60]);

    expect(SpeedReport::markdown($report))->toContain('| Item | Total | Waiting on a person | Spec | Question | Approval | Review | Not waiting | Rejected | Sent back |')
        ->toContain("| #{$item->id} Fix the login | 6h 20m | 3h 5m | 1h 0m | 30m | 15m | 1h 20m | 3h 15m | 1 | 1 |")
        ->toContain('| **Median** | 6h 20m |');
});

test('a question nobody answered counts up to acceptance, and another item\'s waits are not counted', function () {
    $factory = teamFactory(User::factory()->create());
    $t = now()->subDay()->startOfHour();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'completed', 'outcome' => 'accepted', 'outcome_at' => $t->copy()->addHour(), 'created_at' => $t]);
    $step = speedRun($item, $t->copy()->addMinutes(50), $t->copy()->addHour(), 'accepted');
    Decision::query()->create(['factory_id' => $factory->id, 'workflow_run_id' => $step->workflow_run_id, 'question' => 'Skip?', 'status' => 'pending', 'created_at' => $t->copy()->addMinutes(20)]);

    $other = WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'pending', 'created_at' => $t]);
    $otherStep = StepRun::factory()->for(WorkflowRun::factory()->for($other, 'workItem')->create(), 'workflowRun')->create();
    ApprovalRequest::query()->create(['factory_id' => $factory->id, 'step_run_id' => $otherStep->id, 'key' => 'x', 'status' => 'pending', 'created_at' => $t]);

    $waits = speedOf($factory)['items'][0]['waits'];

    expect($waits['question'])->toBe(40 * 60)->and($waits['approval'])->toBe(0)->and($waits['review'])->toBe(600);
});

test('items not accepted, or accepted outside the period, are left out and the open ones are counted', function () {
    $factory = teamFactory(User::factory()->create());
    WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'pending']);
    WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'dismissed']);
    WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'completed', 'outcome' => 'rejected', 'outcome_at' => now()]);
    WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'completed', 'outcome' => 'accepted', 'outcome_at' => now()->subDays(30), 'created_at' => now()->subDays(31)]);
    WorkItem::factory()->for(teamFactory(User::factory()->create()), 'factoryInstance')->create(['status' => 'completed', 'outcome' => 'accepted', 'outcome_at' => now()]);

    $report = speedOf($factory);

    expect($report)->toBe(['items' => [], 'open' => 1])
        ->and(SpeedReport::markdown($report))->toContain('No work item was accepted in this period.')->toContain('1 other work item(s)');
});

test('an approval a tool asks for in a run is tied to the step that asked', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $folder = $ops->pageCreate(Actor::human($owner), ['title' => 'Reports', 'kind' => 'folder']);
    $ops->pageCreate(Actor::human($owner), ['title' => 'Q3', 'kind' => 'page', 'parent_id' => $folder->id]);
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create();
    $step = StepRun::factory()->for(WorkflowRun::factory()->for($item, 'workItem')->create(), 'workflowRun')->create();

    $result = app(ToolExecutor::class)->execute(ToolRegistry::find('delete_page'), new ToolContext($factory, $factory->lead(), stepRun: $step), ['id' => $folder->id]);

    expect($result['approval_required'])->toBeTrue()
        ->and(ApprovalRequest::query()->find($result['approval_id'])?->step_run_id)->toBe($step->id);
});

test('the command prints the table and refuses an unknown factory or a period under a day', function () {
    $factory = teamFactory(User::factory()->create());

    $this->artisan('factory:speed', ['factory' => $factory->uuid])->expectsOutputToContain('| Item | Total |')->assertSuccessful();
    $this->artisan('factory:speed', ['factory' => '999999'])->expectsOutputToContain('No such factory.')->assertFailed();
    $this->artisan('factory:speed', ['factory' => (string) $factory->id, '--days' => '0'])->expectsOutputToContain('--days must be 1 or more.')->assertFailed();
});
