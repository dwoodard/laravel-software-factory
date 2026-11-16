<?php

use App\Contracts\AgentRuntime;
use App\Jobs\ExecuteWorkflowRun;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\StepRun;
use App\Models\ToolCall;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\AgentRuntimes\CodexCliRuntime;
use App\Services\Recovery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;

// The fixtures below are aged against a 10 minute limit.
beforeEach(fn () => config(['factory.stale_after_seconds' => 600]));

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

    $this->artisan('factory:reconcile')->assertSuccessful();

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

    $this->artisan('factory:reconcile')->assertSuccessful();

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

test('a step records the runtime and model it ran with', function () {
    $run = runInState('pending');
    $run->update(['agent_id' => Agent::factory()->create(['runtime' => 'codex-cli', 'model' => 'gpt-5.6-sol'])->id]);
    app()->instance(CodexCliRuntime::class, new class implements AgentRuntime
    {
        public function name(): string
        {
            return 'codex-cli';
        }

        public function available(): bool
        {
            return true;
        }

        public function run(Agent $agent, string $input, ?StepRun $step = null): string
        {
            return 'ok';
        }

        public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
        {
            return 'ok';
        }
    });

    (new ExecuteWorkflowRun($run->id))->handle(app(AgentRuntimeRegistry::class));

    $step = $run->steps()->first();
    expect($step->status)->toBe('completed')->and(data_get($step->input, 'runtime'))->toBe('codex-cli')->and(data_get($step->input, 'model'))->toBe('gpt-5.6-sol')->and(data_get($step->input, 'started_at'))->not->toBeNull();
});

test('a conversation turn that never finished is failed so the user can retry', function () {
    $factory = FactoryInstance::factory()->create();
    $stuck = $factory->conversations()->create(['title' => 'a', 'turn_status' => 'thinking', 'pending_input' => 'hi']);
    $stuck->forceFill(['updated_at' => now()->subMinutes(11)])->saveQuietly();
    $live = $factory->conversations()->create(['title' => 'b', 'turn_status' => 'thinking', 'pending_input' => 'hi']);

    $this->artisan('factory:reconcile')->assertSuccessful();

    expect($stuck->refresh()->turn_status)->toBe('failed')->and($stuck->turn_error)->toContain('Interrupted')->and($stuck->pending_input)->toBeNull()
        ->and($live->refresh()->turn_status)->toBe('thinking');
});

test('the reconciler is scheduled every minute', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'factory:reconcile'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *');
});

test('repeated recovery changes nothing the second time and does not repeat the message', function () {
    $stuck = runInState('running', '11 minutes');
    $stuck->steps()->update(['error' => 'earlier failure']);

    $this->artisan('factory:reconcile')->assertSuccessful();
    $first = $stuck->steps()->first()->error;
    $finishedAt = $stuck->refresh()->finished_at;

    $this->travel(5)->minutes();
    $this->artisan('factory:reconcile')->assertSuccessful();

    expect($stuck->steps()->first()->error)->toBe($first)->and($first)->toBe("earlier failure\n".Recovery::MESSAGE)
        ->and($stuck->refresh()->finished_at->equalTo($finishedAt))->toBeTrue();
});

test('concurrent recovery of one run settles it exactly once', function () {
    $stuck = runInState('running', '11 minutes');
    $recovery = app(Recovery::class);

    expect($recovery->settleRun($stuck->id))->toBe('failed')
        ->and($recovery->settleRun($stuck->id))->toBeNull();
});

test('recovery loses the race cleanly when a worker finishes the run after it was read', function () {
    $stuck = runInState('running', '11 minutes');
    $stuck->steps()->update(['status' => 'completed']);
    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced, $stuck) {
        if (! $raced && str_starts_with(strtolower($query), 'update') && str_contains($query, 'factory_workflow_runs')) {
            $raced = true;
            DB::table('factory_workflow_runs')->where('id', $stuck->id)->update(['status' => 'completed', 'finished_at' => now()]);
        }
    });

    expect(app(Recovery::class)->settleRun($stuck->id))->toBeNull()
        ->and($stuck->refresh()->status)->toBe('completed');
});

test('work that already finished is not changed or failed', function () {
    $done = runInState('completed', '30 minutes');
    $done->steps()->update(['status' => 'completed', 'output' => ['text' => 'result']]);
    $done->workItem->update(['status' => 'completed']);

    $this->artisan('factory:reconcile')->assertSuccessful();

    expect($done->refresh()->status)->toBe('completed')->and($done->steps()->first()->output['text'])->toBe('result')
        ->and($done->workItem->refresh()->status)->toBe('completed');
});

test('a run whose steps all finished but was never marked done is completed, not failed', function () {
    $run = runInState('running', '11 minutes');
    $run->steps()->update(['status' => 'completed', 'output' => ['text' => 'kept']]);

    $this->artisan('factory:reconcile')->assertSuccessful();

    expect($run->refresh()->status)->toBe('completed')->and($run->steps()->first()->output['text'])->toBe('kept')
        ->and($run->workItem->refresh()->status)->toBe('completed');
});

test('a turn whose reply was stored before the worker died is recovered, not failed', function () {
    $factory = FactoryInstance::factory()->create();
    $c = $factory->conversations()->create(['title' => 'a', 'turn_status' => 'thinking', 'pending_input' => 'hi']);
    $c->forceFill(['updated_at' => now()->subMinutes(11)])->saveQuietly();
    DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid(), 'conversation_id' => $c->id, 'agent' => 'x', 'role' => 'assistant',
        'content' => 'the stored reply', 'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed',
        'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10),
    ]);

    $this->artisan('factory:reconcile')->assertSuccessful();

    expect($c->refresh()->turn_status)->toBe('idle')->and($c->turn_error)->toBeNull()
        ->and(ConversationMessage::where('conversation_id', $c->id)->value('content'))->toBe('the stored reply');
});

test('a failed turn keeps its stored messages', function () {
    $factory = FactoryInstance::factory()->create();
    $c = $factory->conversations()->create(['title' => 'a', 'turn_status' => 'thinking', 'pending_input' => 'hi']);
    $c->forceFill(['updated_at' => now()->subMinutes(11)])->saveQuietly();
    DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid(), 'conversation_id' => $c->id, 'agent' => 'x', 'role' => 'user',
        'content' => 'my question', 'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed',
        'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10),
    ]);

    app(Recovery::class)->settleTurn($c->id);
    app(Recovery::class)->settleTurn($c->id);

    expect($c->refresh()->turn_status)->toBe('failed')->and(ConversationMessage::where('conversation_id', $c->id)->count())->toBe(1);
});

test('a tool call a stopped worker left running is failed, never run again, and recovery can be repeated', function () {
    $factory = FactoryInstance::factory()->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create();
    $call = fn (string $status, string $age) => tap(ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $agent->id, 'tool' => 'create_work_item', 'status' => $status]),
        fn (ToolCall $c) => $c->forceFill(['created_at' => now()->sub($age)])->save());
    $stuck = $call('running', '11 minutes');
    $fresh = $call('running', '1 minute');
    $done = $call('completed', '11 minutes');

    $this->artisan('factory:reconcile')->assertSuccessful();
    $this->artisan('factory:reconcile')->assertSuccessful();

    expect($stuck->refresh()->status)->toBe('failed')->and($stuck->error)->toContain('Interrupted')
        ->and($fresh->refresh()->status)->toBe('running')->and($done->refresh()->status)->toBe('completed')
        ->and($factory->workItems()->count())->toBe(0)
        ->and($factory->events()->where('kind', 'tool.interrupted')->count())->toBe(1);
});
