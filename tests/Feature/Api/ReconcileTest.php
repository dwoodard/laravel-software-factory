<?php

use App\Jobs\ExecuteWorkflowRun;
use App\Models\FactoryInstance;
use App\Models\StepRun;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

function runInState(string $status, ?string $startedAgo = null): WorkflowRun
{
    $item = WorkItem::factory()->create(['status' => 'running']);
    $run = WorkflowRun::factory()->for($item, 'workItem')->create(['status' => $status, 'started_at' => $startedAgo ? now()->sub($startedAgo) : null]);
    StepRun::factory()->for($run, 'workflowRun')->create(['status' => $status === 'running' ? 'running' : 'pending']);

    return $run;
}

test('a run that stopped making progress is failed together with its step and work item', function () {
    $stuck = runInState('running', '11 minutes');
    $fresh = runInState('running', '1 minute');

    $this->artisan('lsf:reconcile')->assertSuccessful();

    expect($stuck->refresh()->status)->toBe('failed')
        ->and($stuck->steps()->first()->status)->toBe('failed')
        ->and($stuck->steps()->first()->error)->toContain('Interrupted')
        ->and($stuck->workItem->refresh()->status)->toBe('failed')
        ->and($fresh->refresh()->status)->toBe('running');
});

test('a pending run that was never picked up is queued again', function () {
    Queue::fake();
    $lost = runInState('pending');
    $lost->forceFill(['created_at' => now()->subMinutes(10)])->save();
    $recent = runInState('pending');

    $this->artisan('lsf:reconcile')->assertSuccessful();

    Queue::assertPushed(ExecuteWorkflowRun::class, 1);
    Queue::assertPushed(ExecuteWorkflowRun::class, fn ($job) => $job->workflowRunId === $lost->id);
    expect($recent->refresh()->status)->toBe('pending');
});

test('running the same run twice does the work once', function () {
    $run = runInState('pending');
    $run->steps()->update(['status' => 'pending']);
    $run->update(['status' => 'running']);

    (new ExecuteWorkflowRun($run->id))->handle(app(AgentRuntimeRegistry::class));

    expect($run->refresh()->status)->toBe('running')->and($run->steps()->first()->status)->toBe('pending');
});

test('a conversation turn that never finished is failed so the user can retry', function () {
    $factory = FactoryInstance::factory()->create();
    $stuck = $factory->conversations()->create(['title' => 'a', 'turn_status' => 'thinking', 'pending_input' => 'hi']);
    $stuck->forceFill(['updated_at' => now()->subMinutes(11)])->saveQuietly();
    $live = $factory->conversations()->create(['title' => 'b', 'turn_status' => 'thinking', 'pending_input' => 'hi']);

    $this->artisan('lsf:reconcile')->assertSuccessful();

    expect($stuck->refresh()->turn_status)->toBe('failed')->and($stuck->turn_error)->toContain('Interrupted')->and($stuck->pending_input)->toBeNull()
        ->and($live->refresh()->turn_status)->toBe('thinking');
});

test('the reconciler is scheduled every minute', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'lsf:reconcile'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *');
});
