<?php

use App\Actions\StartWorkItemRun;
use App\Models\Agent;
use App\Models\Decision;
use App\Models\FactoryChange;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\StepRun;
use App\Models\ToolCall;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Pipeline\PipelineRunner;
use App\Services\AgentRuntimes\ClaudeCliRuntime;
use App\Services\AgentToolServer;
use App\Services\CronRunner;
use App\Services\Recovery;
use App\Services\TrialReport;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ScriptedRuntime;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

/** @return array{0: User, 1: FactoryInstance} an owner and a factory started from the Dev team template */
function devTeam(): array
{
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent();
    FactoryOperations::for($factory)->templateApply(Actor::human($owner), 'dev-team');
    Workspace::for($factory->project)->sync(sourceRepo('pipeline'));

    return [$owner, $factory];
}

test('the Dev team template gives each agent its pipeline duty', function () {
    [, $factory] = devTeam();

    expect($factory->agents()->pluck('duty', 'name')->all())->toEqual(['Lead' => 'planner', 'Developer' => 'developer', 'Tester' => 'tester', 'Reviewer' => 'reviewer']);

    $team = FactoryOperations::for($factory)->pipelineTeam();
    expect($team['developer']->name)->toBe('Developer')->and($team['planner']->name)->toBe('Lead')
        ->and($team['tester']->name)->toBe('Tester')->and($team['reviewer']->name)->toBe('Reviewer');
});

test('a pipeline needs exactly one developer and at most one reviewer, and planner and tester are optional', function () {
    [$owner, $factory] = devTeam();
    $ops = FactoryOperations::for($factory);
    $agent = fn (string $name) => $factory->agents()->where('name', $name)->first();

    $ops->agentDutySet(Actor::human($owner), $agent('Tester'), 'none');
    $ops->agentDutySet(Actor::human($owner), $agent('Lead'), 'none');
    expect($ops->pipelineTeam())->planner->toBeNull()->tester->toBeNull();

    $ops->agentDutySet(Actor::human($owner), $agent('Tester'), 'reviewer');
    expect(fn () => $ops->pipelineTeam())->toThrow(OperationException::class, '2 agents with the reviewer duty');

    $ops->agentDutySet(Actor::human($owner), $agent('Tester'), 'none');
    $ops->agentDutySet(Actor::human($owner), $agent('Developer'), 'none');
    expect(fn () => $ops->pipelineTeam())->toThrow(OperationException::class, 'no developer');
});

test('only a person sets a duty, to a known one, in Settings or the operation', function () {
    [$owner, $factory] = devTeam();
    $ops = FactoryOperations::for($factory);
    $tester = $factory->agents()->where('name', 'Tester')->first();

    expect(fn () => $ops->agentDutySet(Actor::agent($factory->lead()), $tester, 'developer'))->toThrow(OperationException::class, 'Only a person')
        ->and(fn () => $ops->agentDutySet(Actor::human($owner), $tester, 'boss'))->toThrow(OperationException::class, 'one of');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent?m={$tester->handle}", ['duty' => 'none'])->assertSessionHasNoErrors();
    expect($tester->refresh()->duty)->toBe('none')
        ->and($factory->events()->where('kind', 'agent.duty')->where('subject', "agent:{$tester->id}")->count())->toBe(2);

    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $this->actingAs($member)->patch("/factories/{$factory->uuid}/agent?m={$tester->handle}", ['duty' => 'tester'])->assertForbidden();
});

/** A run of a new work item in the factory, with one step for its developer. */
function pipelineRun(FactoryInstance $factory): WorkflowRun
{
    $item = $factory->workItems()->create(['title' => 'Change '.uniqid(), 'spec_status' => 'ready']);
    $run = $item->runs()->create(['agent_id' => $factory->agents()->where('duty', 'developer')->value('id'), 'status' => 'running']);
    $run->steps()->create(['step_key' => 'implement-1', 'type' => 'ai']);

    return $run;
}

test('two runs each get their own copy on their own branch, and never see each other\'s files', function () {
    [$owner, $factory] = devTeam();
    $developer = $factory->agents()->where('duty', 'developer')->first();
    [$a, $b] = [pipelineRun($factory), pipelineRun($factory)];
    $context = fn (WorkflowRun $run) => new ToolContext($factory, $developer, stepRun: $run->steps()->first());

    app(ToolExecutor::class)->execute(ToolRegistry::find('write_file'), $context($a), ['path' => 'only-a.txt', 'content' => 'from a']);
    app(ToolExecutor::class)->execute(ToolRegistry::find('write_file'), $context($b), ['path' => 'only-b.txt', 'content' => 'from b']);

    $copyA = WorkingCopy::forRun($a);
    $copyB = WorkingCopy::forRun($b);
    expect(file_exists($copyA->root.'/only-a.txt'))->toBeTrue()->and(file_exists($copyA->root.'/only-b.txt'))->toBeFalse()
        ->and(file_exists($copyB->root.'/only-b.txt'))->toBeTrue()->and(file_exists($copyB->root.'/only-a.txt'))->toBeFalse()
        ->and(file_exists(WorkingCopy::for($factory)->root.'/only-a.txt'))->toBeFalse()
        ->and(file_exists(Workspace::for($factory->project)->root.'/only-a.txt'))->toBeFalse()
        ->and($copyA->root)->not->toStartWith(WorkingCopy::for($factory)->root.'/');

    expect(trim((string) Process::path($copyA->root)->run(['git', 'branch', '--show-current'])->output()))->toBe("factory/wi-{$a->work_item_id}-r{$a->id}")
        ->and($copyA->head())->toBe(trim((string) Process::path(Workspace::for($factory->project)->root)->run(['git', 'rev-parse', 'HEAD'])->output()));

    // The read tools in a run read that run's copy.
    $read = app(ToolExecutor::class)->execute(ToolRegistry::find('read_file'), $context($a), ['path' => 'only-a.txt']);
    expect(json_encode($read))->toContain('from a');
});

test('a run copy is removed only from its own folder, and old ones are pruned', function () {
    [, $factory] = devTeam();
    $run = pipelineRun($factory);
    $copy = WorkingCopy::forRun($run);
    $copy->prepare();

    $run->update(['status' => 'completed', 'finished_at' => now()->subDays(15)]);
    $fresh = pipelineRun($factory);
    WorkingCopy::forRun($fresh)->prepare();

    $this->artisan('factory:workspaces:prune')->assertSuccessful();
    expect(is_dir($copy->root))->toBeFalse()->and(is_dir(WorkingCopy::forRun($fresh)->root))->toBeTrue();

    expect(WorkingCopy::forRun($fresh)->destroy())->toBeTrue()->and(is_dir(WorkingCopy::forRun($fresh)->root))->toBeFalse();
});

test('an old run copy whose change set still waits for review is kept, and goes once it is decided', function () {
    [, $factory] = devTeam();
    $run = pipelineRun($factory);
    $copy = WorkingCopy::forRun($run);
    $copy->prepare();
    $run->update(['status' => 'completed', 'finished_at' => now()->subDays(15)]);
    $set = $run->changeSet()->create(['factory_id' => $factory->id, 'work_item_id' => $run->work_item_id, 'base_commit' => str_repeat('a', 40), 'branch' => 'factory/wi-'.$run->work_item_id]);

    $this->artisan('factory:workspaces:prune')->assertSuccessful();
    expect(is_dir($copy->root))->toBeTrue();

    $set->update(['status' => 'rejected', 'decided_at' => now()]);
    $this->artisan('factory:workspaces:prune')->assertSuccessful();
    expect(is_dir($copy->root))->toBeFalse();
});

test('a pipeline step offers and allows only its duty\'s tools, and never bash', function () {
    [, $factory] = devTeam();
    $developer = $factory->agents()->where('duty', 'developer')->first();
    $run = pipelineRun($factory);
    $step = $run->steps()->first();
    $step->update(['input' => ['duty' => 'developer']]);
    $context = new ToolContext($factory, $developer, stepRun: $step);
    $call = fn (string $tool, array $input = []) => app(ToolExecutor::class)->execute(ToolRegistry::find($tool), $context, $input);

    // The developer has bash and the page tools switched on, but a step does not offer them.
    expect($developer->tools()->wherePivot('enabled', true)->pluck('name')->all())->toContain('bash', 'write_page', 'delegate_task');
    $offered = array_keys(AgentToolServer::toolsFor($developer, $step));
    expect($offered)->toContain('edit_file', 'write_file', 'run_check', 'show_diff', 'get_work_item')->not->toContain('bash', 'write_page', 'delegate_task', 'team_send', 'create_cron_job', 'ask_person');

    expect($call('bash', ['command' => 'echo hi'])['error'])->toContain('not enabled')
        ->and($call('write_page', ['title' => 'x', 'html' => 'x'])['error'])->toContain('not enabled')
        ->and($call('write_file', ['path' => 'new.txt', 'content' => "hello\n"]))->toHaveKey('path');

    // Outside a pipeline step the same agent keeps its tools.
    expect(array_keys(AgentToolServer::toolsFor($developer)))->toContain('bash', 'write_page');
});

test('show_diff shows a run\'s change since its base commit, new files included and secrets left out', function () {
    [, $factory] = devTeam();
    $developer = $factory->agents()->where('duty', 'developer')->first();
    $run = pipelineRun($factory);
    $copy = WorkingCopy::forRun($run);
    $copy->prepare();
    $run->update(['base_commit' => $copy->head()]);
    $step = $run->steps()->first();
    $step->update(['input' => ['duty' => 'developer']]);
    $context = new ToolContext($factory, $developer, stepRun: $step);
    $call = fn (string $tool, array $input = []) => app(ToolExecutor::class)->execute(ToolRegistry::find($tool), $context, $input);

    $call('edit_file', ['path' => 'app/Greeter.php', 'old_text' => "return 'hello';", 'new_text' => "return 'hello there';"]);
    $call('write_file', ['path' => 'docs/new.md', 'content' => "# New\n"]);
    file_put_contents($copy->root.'/keys/new.pem', "SECRET\n");

    $diff = $call('show_diff');
    expect(array_column($diff['files'], 'path'))->toEqualCanonicalizing(['app/Greeter.php', 'docs/new.md'])
        ->and($diff['diff'])->toContain("+        return 'hello there';")->toContain('+# New')->not->toContain('SECRET')
        ->and($diff['insertions'])->toBe(2)->and($diff['deletions'])->toBe(1)->and($diff['base'])->toBe($run->base_commit);
});

/** A work item with an approved spec: the greeter must say "hello there", checked by a grep, and reviewed for wording. */
function readyItem(User $owner, FactoryInstance $factory): WorkItem
{
    $ops = FactoryOperations::for($factory);
    $ops->checksUpdate(Actor::human($owner), ['setup' => 'true', 'test' => 'grep -q "hello there" app/Greeter.php']);
    $item = $ops->workItemCreate(Actor::human($owner), ['title' => 'Greet warmly', 'description' => 'say hello there']);
    $ops->specDraft(Actor::human($owner), $item, ['goal' => 'The greeter says hello there.', 'scope' => ['in' => ['app/Greeter.php'], 'out' => ['migrations']], 'criteria' => [
        ['text' => 'The greeter says hello there', 'kind' => 'check', 'check_name' => 'test'],
        ['text' => 'The wording is friendly', 'kind' => 'review'],
    ]]);
    $ops->specApprove(Actor::human($owner), $item);

    return $item->refresh();
}

function greet(string $from, string $to): array
{
    return ['edit_file', ['path' => 'app/Greeter.php', 'old_text' => "return '{$from}';", 'new_text' => "return '{$to}';"]];
}

/** The reviewer judges the review criterion, then ends its answer with its must-fix line. */
function reviewer(string $mustFix = 'MUST-FIX: none'): Closure
{
    return function (Agent $agent, StepRun $step) use ($mustFix) {
        $criterion = $step->workflowRun->workItem->criteria()->where('kind', 'review')->first();
        app(ToolExecutor::class)->execute(ToolRegistry::find('judge_criterion'), new ToolContext($agent->factoryInstance, $agent, stepRun: $step), ['criterion_id' => $criterion->id, 'pass' => true, 'reason' => 'It says hello there.']);

        return "Read the diff.\n\n{$mustFix}";
    };
}

function scripted(array $script): ScriptedRuntime
{
    $runtime = new ScriptedRuntime($script);
    app()->instance(ClaudeCliRuntime::class, $runtime);

    return $runtime;
}

test('a ready work item runs the pipeline with nobody watching: a failed verify goes back to implement, and the fix is packaged for review', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $runtime = scripted([
        'plan' => ['text' => 'Change the return value in app/Greeter.php.'],
        'implement-1' => ['calls' => [greet('hello', 'hi')], 'text' => 'Changed it.'],
        'test-1' => ['text' => 'Nothing to add.'],
        'implement-2' => ['calls' => [greet('hi', 'hello there'), ['run_check', ['name' => 'test']], ['show_diff']], 'text' => 'Fixed it.'],
        'review-2' => reviewer(),
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();

    expect($run->status)->toBe('completed')
        ->and($run->steps()->orderBy('id')->pluck('step_key')->all())->toBe(['prepare', 'plan', 'implement-1', 'test-1', 'verify-1', 'implement-2', 'verify-2', 'review-2', 'package'])
        ->and($run->steps()->where('status', '!=', 'completed')->count())->toBe(0)
        ->and(data_get($run->steps()->where('step_key', 'verify-1')->first()->output, 'passed'))->toBeFalse()
        ->and($item->refresh()->status)->toBe('in_review');

    // The second round was told what failed, with the check's output, and the plan; never the conversation.
    expect($runtime->prompts['implement-2'])->toContain('What failed in the last round')->toContain('The greeter says hello there')->toContain('exit 1')
        ->and($runtime->prompts['implement-1'])->toContain('## The plan')->toContain('Change the return value')->not->toContain('What failed');

    $set = $run->changeSet;
    expect($set->status)->toBe('pending_review')->and($set->files_changed)->toBe(1)->and($set->files[0]['path'])->toBe('app/Greeter.php')
        ->and($set->base_commit)->toBe($run->base_commit)->and($set->commit)->not->toBeNull()
        ->and(collect($set->criteria_summary)->pluck('status')->all())->toBe(['pass', 'pass']);

    // The patch applies onto the base commit in a fresh clone of the project.
    $patch = Storage::disk('local')->get($set->patch_path);
    $clone = sys_get_temp_dir().'/factory-apply-'.uniqid();
    Process::run(['git', 'clone', '-q', Workspace::for($factory->project)->root, $clone]);
    file_put_contents($clone.'/change.patch', $patch);
    $applied = Process::path($clone)->run(['git', '-c', 'user.email=t@t', '-c', 'user.name=t', 'am', '-q', 'change.patch']);
    expect($applied->successful())->toBeTrue()->and(file_get_contents($clone.'/app/Greeter.php'))->toContain("return 'hello there';");
    File::deleteDirectory($clone);
});

test('after the last round the run packages what it has, so a person sees the attempt', function () {
    config(['factory.pipeline.max_rounds' => 2]);
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [greet('hello', 'hi')]],
        'test-1' => ['text' => 'Ok.'],
        'implement-2' => ['calls' => [greet('hi', 'hey')]],
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();

    expect($run->status)->toBe('completed_with_failures')
        ->and($run->steps()->orderBy('id')->pluck('step_key')->all())->toBe(['prepare', 'plan', 'implement-1', 'test-1', 'verify-1', 'implement-2', 'verify-2', 'package'])
        ->and($run->changeSet->criteria_summary[0]['status'])->toBe('fail')
        ->and($item->refresh()->status)->toBe('in_review');
});

test('a first round that changes nothing ends the run as no_change, with nothing to review', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    scripted(['plan' => ['text' => 'Plan.'], 'implement-1' => ['text' => 'It already says hello there, I think.']]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();

    expect($run->status)->toBe('no_change')->and($run->changeSet)->toBeNull()->and($item->refresh()->status)->toBe('completed')
        ->and(data_get($run->steps()->where('step_key', 'implement-1')->first()->output, 'text'))->toContain('already says');
});

test('a must-fix finding from the reviewer runs one more round with the findings', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $runtime = scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer("MUST-FIX:\n- The comment above the method still says hello."),
        'implement-2' => ['calls' => [['write_file', ['path' => 'app/Notes.md', 'content' => "fixed\n"]]]],
        'review-2' => reviewer(),
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();

    expect($run->steps()->orderBy('id')->pluck('step_key')->all())->toBe(['prepare', 'plan', 'implement-1', 'test-1', 'verify-1', 'review-1', 'implement-2', 'verify-2', 'review-2', 'package'])
        ->and($runtime->prompts['implement-2'])->toContain('What the reviewer said must be fixed')->toContain('The comment above the method still says hello')
        ->and(data_get($run->steps()->where('step_key', 'review-1')->first()->output, 'must_fix'))->toBe(['The comment above the method still says hello.']);
});

test('a change outside the scope is packaged with a failed scope criterion', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there'), ['write_file', ['path' => 'config/extra.php', 'content' => "<?php\n"]]]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();
    $scope = collect($run->changeSet->criteria_summary)->firstWhere('kind', 'scope');

    expect($run->status)->toBe('completed_with_failures')->and($scope['status'])->toBe('fail')->and($scope['detail'])->toContain('config/extra.php')->not->toContain('app/Greeter.php');
});

test('a run a stopped worker left behind carries on at the step that did not finish, and that step is told so', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $runtime = scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => function () {
            throw new RuntimeException('The worker stopped.');
        },
    ]);
    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();
    expect($run->status)->toBe('failed');

    // The step was left running when its worker died, which is what recovery finds.
    $run->steps()->where('step_key', 'implement-1')->update(['status' => 'running']);
    $resumed = scripted([
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);
    $outcome = app(PipelineRunner::class)->run($run->refresh());

    expect($outcome)->toBe('completed')->and($resumed->prompts)->not->toHaveKey('plan')
        ->and($resumed->prompts['implement-1'])->toContain('an earlier attempt at this step was interrupted')
        ->and($run->steps()->where('step_key', 'implement-1')->value('attempts'))->toBe(2);
});

test('a ready item in a factory without a developer is refused with the reason', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    FactoryOperations::for($factory)->agentDutySet(Actor::human($owner), $factory->agents()->where('duty', 'developer')->first(), 'none');

    expect(fn () => app(StartWorkItemRun::class)->handle($item, $owner))->toThrow(OperationException::class, 'no developer');
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/{$item->id}/run")->assertSessionHasErrors('run');
    expect($item->runs()->count())->toBe(0);
});

/** A ready item run straight through to a change set waiting for review. */
function packaged(User $owner, FactoryInstance $factory): WorkItem
{
    $item = readyItem($owner, $factory);
    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);
    app(StartWorkItemRun::class)->handle($item, $owner);

    return $item->refresh();
}

test('a change set shows what its run cost, and an unpriced model adds nothing', function () {
    [$owner, $factory] = devTeam();
    $item = packaged($owner, $factory);
    $run = $item->changeSets()->latest('id')->first()->workflowRun;
    config(['factory.prices' => ['claude-cli/sonnet' => [3.0, 15.0]]]);
    $run->steps()->create(['step_key' => 'extra-priced', 'type' => 'agent', 'status' => 'completed', 'input' => ['runtime' => 'claude-cli', 'model' => 'sonnet', 'usage' => ['input_tokens' => 1_000_000, 'output_tokens' => 100_000]]]);
    $run->steps()->create(['step_key' => 'extra-unpriced', 'type' => 'agent', 'status' => 'completed', 'input' => ['runtime' => 'claude-cli', 'model' => 'unknown-model', 'usage' => ['input_tokens' => 5_000_000, 'output_tokens' => 0]]]);

    Sanctum::actingAs($owner, ['*']);
    $this->getJson("/api/v1/work-items/{$item->id}/change-set")->assertOk()->assertJsonPath('data.cost', 4.5);
});

test('the owner accepts a change through the API, which records the outcome, and a member cannot', function () {
    [$owner, $factory] = devTeam();
    $item = packaged($owner, $factory);
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $url = "/api/v1/work-items/{$item->id}/change-set";

    Sanctum::actingAs($member, ['*']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'pending_review')->assertJsonPath('data.files.0.path', 'app/Greeter.php');
    expect($this->get("{$url}/patch")->assertOk()->getContent())->toContain("+        return 'hello there';");
    $this->postJson("{$url}/decide", ['decision' => 'accept'])->assertForbidden();

    Sanctum::actingAs($owner, ['*']);
    $this->postJson("{$url}/decide", ['decision' => 'reject'])->assertUnprocessable()->assertJsonValidationErrors('decision');
    $this->postJson("{$url}/decide", ['decision' => 'accept'])->assertOk()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.decided_by', $owner->name);
    $this->postJson("{$url}/decide", ['decision' => 'reject', 'reason' => 'late'])->assertUnprocessable();

    expect($item->refresh())->outcome->toBe('accepted')->status->toBe('completed')->outcome_at->not->toBeNull()
        ->and(fn () => FactoryOperations::for($factory)->changeSetDecide(Actor::agent($factory->lead()), $item->changeSets()->first(), true))->toThrow(OperationException::class, 'Only a person');
});

test('the work item pane shows the change with its patch, and rejecting records the reason', function () {
    [$owner, $factory] = devTeam();
    $item = packaged($owner, $factory);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$item->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedItem.changeSet.status', 'pending_review')->where('selectedItem.changeSet.plan', 'Plan.')
        ->where('selectedItem.changeSet.patch', fn (string $patch) => str_contains($patch, "+        return 'hello there';")));

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/{$item->id}/change-set/decide", ['decision' => 'reject', 'category' => 'wrong-goal', 'reason' => 'Wrong greeting.'])->assertSessionHasNoErrors();
    expect($item->refresh())->outcome->toBe('rejected')->outcome_reason->toBe('Wrong greeting.');
});

test('retry with a note sets the change aside and starts a new run that sees the note', function () {
    [$owner, $factory] = devTeam();
    $item = packaged($owner, $factory);
    $first = $item->changeSets()->first();
    $runtime = scripted([
        'plan' => ['text' => 'Plan again.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/{$item->id}/change-set/retry", ['note' => 'Also greet by name.'])->assertSessionHasNoErrors();

    expect($first->refresh()->status)->toBe('superseded')
        ->and($item->refresh()->runs()->count())->toBe(2)
        ->and($item->changeSets()->latest('id')->first()->status)->toBe('pending_review')
        ->and($runtime->prompts['plan'])->toContain('Also greet by name.');
});

test('a run over its time limit is packaged as it stands, with the limit recorded', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => function (Agent $agent, StepRun $step) {
            app(ToolExecutor::class)->execute(ToolRegistry::find('edit_file'), new ToolContext($agent->factoryInstance, $agent, stepRun: $step), greet('hello', 'hi')[1]);
            // The developer took so long that the run is over its limit when this step ends.
            $step->workflowRun->update(['started_at' => now()->subSeconds(config('factory.run_timeout_seconds') + 10)]);

            return 'Slow work.';
        },
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();

    expect($run->status)->toBe('completed_with_failures')->and(data_get($run->definition, 'limit'))->toBe('time')
        ->and($run->steps()->orderBy('id')->pluck('step_key')->all())->toBe(['prepare', 'plan', 'implement-1', 'package'])
        ->and(collect($run->changeSet->criteria_summary)->firstWhere('kind', 'limit')['detail'])->toContain('time limit');
});

test('a step that runs out of tool calls is refused the next one, and told on its last', function () {
    config(['factory.pipeline.max_tool_calls_per_step' => 2]);
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $runtime = scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [['show_diff'], greet('hello', 'hello there'), ['show_diff']]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);

    app(StartWorkItemRun::class)->handle($item, $owner);

    [$first, $second, $third] = $runtime->results['implement-1'];
    expect($first)->not->toHaveKey('note')->and($second['note'])->toContain('last tool call')->and($third['error'])->toContain('used all 2');
});

test('a CLI agent\'s own reads do not use up a step\'s tool calls', function () {
    config(['factory.pipeline.max_tool_calls_per_step' => 2]);
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $results = [];
    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => function (Agent $agent, StepRun $step) use (&$results): string {
            foreach (range(1, 5) as $i) {
                ToolCall::query()->create(['factory_id' => $agent->factory_id, 'agent_id' => $agent->id, 'step_run_id' => $step->id, 'tool' => 'cli_read', 'status' => 'completed', 'input' => ['path' => "f{$i}.php"], 'duration_ms' => 0]);
            }
            $context = new ToolContext($agent->factoryInstance, $agent, stepRun: $step);
            foreach ([1, 2] as $n) {
                $results[] = app(ToolExecutor::class)->execute(ToolRegistry::find('show_diff'), $context, []);
            }

            return 'Done.';
        },
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);

    app(StartWorkItemRun::class)->handle($item, $owner);

    expect($results)->toHaveCount(2)->and($results[0])->not->toHaveKey('error')->and($results[1])->not->toHaveKey('error')
        ->and($results[1]['note'] ?? '')->toContain('last tool call');
});

test('reconcile picks up a code-change run whose steps stopped moving, and fails one whose step keeps dying', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    scripted(['plan' => function () {
        throw new RuntimeException('Worker died.');
    }]);
    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();
    // As a worker that died would leave it: the run running, its step running, nothing touched for a while.
    $run->update(['status' => 'running', 'finished_at' => null]);
    $run->steps()->where('step_key', 'plan')->update(['status' => 'running', 'updated_at' => now()->subHour()]);
    $run->steps()->update(['updated_at' => now()->subHour()]);

    $resumed = scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);
    expect(app(Recovery::class)->run()['resumed'])->toBe(1)
        ->and($run->refresh()->status)->toBe('completed')->and($resumed->prompts['plan'])->toContain('interrupted');

    // A step tried three times fails the run instead of going round again.
    $other = $factory->workItems()->create(['title' => 'x', 'spec_status' => 'ready']);
    $stuck = $other->runs()->create(['status' => 'running', 'started_at' => now()->subHour(), 'definition' => ['job' => 'code-change']]);
    $stuck->steps()->create(['step_key' => 'prepare', 'type' => 'system', 'status' => 'running', 'attempts' => 3]);
    $stuck->steps()->update(['updated_at' => now()->subHour()]);
    app(Recovery::class)->run();
    expect($stuck->refresh()->status)->toBe('failed')->and($other->refresh()->status)->toBe('failed');
});

test('changes to how a factory works go in its change log with before, after, reason and who decided', function () {
    [$owner, $factory] = devTeam();
    $ops = FactoryOperations::for($factory);
    $developer = $factory->agents()->where('duty', 'developer')->first();
    $lead = $factory->lead();

    // The template's own changes are there, with the template as the reason.
    expect(FactoryChange::query()->where('factory_id', $factory->id)->where('kind', 'duty')->count())->toBe(4)
        ->and(FactoryChange::query()->where('factory_id', $factory->id)->value('reason'))->toBe('Started from the Dev team template');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent?m={$developer->handle}", ['instructions' => 'Write tests first.', 'reason' => 'Fewer broken runs.'])->assertSessionHasNoErrors();
    $ops->checksUpdate(Actor::human($owner), ['lint' => 'true']);
    $this->actingAs($owner)->put("/factories/{$factory->uuid}/agent/tools?m={$developer->handle}", ['tools' => [['id' => ToolDefinition::where('name', 'read_file')->value('id'), 'enabled' => true]]])->assertSessionHasNoErrors();

    $latest = collect($ops->changes())->take(3)->values();
    expect($latest->pluck('kind')->all())->toBe(['tools', 'checks', 'prompt'])
        ->and($latest[2]['reason'])->toBe('Fewer broken runs.')->and($latest[2]['after'])->toBe(['instructions' => 'Write tests first.'])
        ->and($latest[2]['decided_by'])->toBe($owner->name)->and($latest[2]['subject_name'])->toBe('Developer')
        ->and($latest[1]['after'])->toHaveKey('lint')->and($latest[0]['after']['enabled'])->toBe(['read_file']);

    // An agent must say why; with a reason its change is logged as its own.
    expect(callTool('update_team_member', $lead, ['member' => $developer->handle, 'instructions' => 'Be brief.'])['error'])->toContain('say why in reason')
        ->and($developer->refresh()->instructions)->toBe('Write tests first.');
    callTool('update_team_member', $lead, ['member' => $developer->handle, 'instructions' => 'Be brief.', 'reason' => 'Answers were too long.']);
    expect($ops->changes()[0])->toMatchArray(['kind' => 'prompt', 'reason' => 'Answers were too long.', 'decided_by' => 'agent:Lead']);

    // A lane is not how the factory works, so it needs no reason and is not logged.
    $count = count($ops->changes());
    callTool('update_team_member', $lead, ['member' => $developer->handle, 'lane' => 'Owns the API.']);
    expect(count($ops->changes()))->toBe($count);

    // The log is append-only, and Settings shows it.
    expect(fn () => FactoryChange::query()->first()->update(['reason' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => FactoryChange::query()->first()->delete())->toThrow(LogicException::class);
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('changes.0.kind', 'prompt');
});

test('a run of a work item without an approved spec cannot change code or run commands, whoever started it', function () {
    [$owner, $factory] = devTeam();
    $developer = $factory->agents()->where('duty', 'developer')->first();
    $item = $factory->workItems()->create(['title' => 'Scheduled: tidy', 'source' => 'cron']);
    $run = $item->runs()->create(['agent_id' => $developer->id, 'status' => 'running']);
    $step = $run->steps()->create(['step_key' => 'ai', 'type' => 'ai']);
    $call = fn (string $tool, array $input) => app(ToolExecutor::class)->execute(ToolRegistry::find($tool), new ToolContext($factory, $developer, stepRun: $step), $input);

    expect($call('write_file', ['path' => 'x.txt', 'content' => "x\n"])['error'])->toContain('not enabled')
        ->and($call('bash', ['command' => 'id'])['error'])->toContain('not enabled')
        ->and($call('read_file', ['path' => 'README.md']))->not->toHaveKey('error');

    $item->update(['spec_status' => 'ready']);
    expect($call('write_file', ['path' => 'x.txt', 'content' => "x\n"]))->toHaveKey('path');
});

test('a scheduled job with a spec its owner approved ahead of time fires a ready item that runs the pipeline', function () {
    [$owner, $factory] = devTeam();
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['setup' => 'true', 'test' => 'grep -q "hello there" app/Greeter.php']);
    $job = $factory->cronJobs()->create(['name' => 'Nightly greeting', 'schedule' => '0 2 * * *', 'prompt' => 'Keep the greeting warm.']);

    $spec = ['goal' => 'The greeter says hello there.', 'scope' => ['in' => ['app/Greeter.php']], 'criteria' => [['text' => 'It says hello there', 'kind' => 'check', 'check_name' => 'test']]];
    expect(fn () => FactoryOperations::for($factory)->cronTemplateSet(Actor::agent($factory->lead()), $job, $spec))->toThrow(OperationException::class, 'Only a person');
    $this->actingAs($owner)->put("/factories/{$factory->uuid}/cron/{$job->id}/template", ['goal' => 'x', 'criteria' => [['text' => 'x', 'kind' => 'check', 'check_name' => 'deploy']]])->assertSessionHasErrors('template');
    $this->actingAs($owner)->put("/factories/{$factory->uuid}/cron/{$job->id}/template", $spec)->assertSessionHasNoErrors();

    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
    ]);
    // Without a reviewer the run goes from verify to package.
    FactoryOperations::for($factory)->agentDutySet(Actor::human($owner), $factory->agents()->where('duty', 'reviewer')->first(), 'none');
    app(CronRunner::class)->fire($job->refresh(), '2026-11-26 02:00');

    $item = $factory->workItems()->where('source', 'cron')->latest('id')->first();
    expect($item)->spec_status->toBe('ready')->spec_approved_by_user_id->toBe($owner->id)->goal->toBe('The greeter says hello there.')
        ->and($item->criteria()->value('check_name'))->toBe('test')
        ->and($item->runs()->first()->status)->toBe('completed')->and($item->status)->toBe('in_review');
});

test('a planner that asks the person parks the run until they answer, then plans again with the answer', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $first = scripted(['plan' => ['calls' => [['ask_person', ['question' => 'Warm or formal?', 'options' => ['warm', 'formal']]]], 'text' => 'Asked.']]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();
    $decision = Decision::query()->where('workflow_run_id', $run->id)->first();
    expect($run->status)->toBe('waiting')->and($decision->status)->toBe('pending')
        ->and($run->steps()->where('step_key', 'plan')->value('status'))->toBe('waiting')
        ->and(app(Recovery::class)->run()['resumed'])->toBe(0);

    $second = scripted([
        'plan' => ['text' => 'Warm it is.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);
    FactoryOperations::for($factory)->decisionAnswer(Actor::human($owner), $decision, 'warm');

    expect($run->refresh()->status)->toBe('completed')
        ->and($second->prompts['plan'])->toContain('Answers from the person')->toContain('Warm or formal?')->toContain('A: warm')
        ->and($run->steps()->where('step_key', 'plan')->value('attempts'))->toBe(2);
});

test('a run that spends more than its budget on models is packaged as it stands', function () {
    config(['factory.pipeline.max_run_cost_usd' => 1.00, 'factory.prices' => ['claude-cli/sonnet' => [2.00, 10.00]]]);
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => function (Agent $agent, StepRun $step) {
            app(ToolExecutor::class)->execute(ToolRegistry::find('edit_file'), new ToolContext($agent->factoryInstance, $agent, stepRun: $step), greet('hello', 'hello there')[1]);
            // 200k tokens out at $10 a million is $2, over the $1 budget.
            $step->update(['input' => [...(array) $step->refresh()->input, 'usage' => ['input_tokens' => 1000, 'output_tokens' => 200_000]]]);

            return 'Expensive.';
        },
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();

    expect(PipelineRunner::cost($run))->toBeGreaterThan(2.0)
        ->and(data_get($run->definition, 'limit'))->toBe('cost')->and($run->status)->toBe('completed_with_failures')
        ->and($run->steps()->orderBy('id')->pluck('step_key')->last())->toBe('package');
});

test('the trial records review time, the manual estimate, why a change was rejected, and whether the spec was edited', function () {
    [$owner, $factory] = devTeam();
    $item = packaged($owner, $factory);
    $set = $item->changeSets()->first();
    expect($set->review_opened_at)->toBeNull();

    // A member looking does not start the owner's review; the owner opening the item does.
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $this->actingAs($member)->get("/factories/{$factory->uuid}?item={$item->id}")->assertOk();
    expect($set->refresh()->review_opened_at)->toBeNull();
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$item->id}")->assertOk();
    expect($set->refresh()->review_opened_at)->not->toBeNull();

    $this->travel(4)->minutes();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/{$item->id}/change-set/decide", ['decision' => 'accept', 'minutes' => 45])->assertSessionHasNoErrors();
    expect($set->refresh())->manual_estimate_minutes->toBe(45)->reject_category->toBeNull()
        ->and((int) $set->review_opened_at->diffInMinutes($set->decided_at))->toBe(4);

    // A rejection needs what was wrong as well as why.
    $other = packaged($owner, $factory);
    $ops = FactoryOperations::for($factory);
    expect(fn () => $ops->changeSetDecide(Actor::human($owner), $other->changeSets()->first(), false, 'No.'))->toThrow(OperationException::class, 'Pick what was wrong');
    $ops->changeSetDecide(Actor::human($owner), $other->changeSets()->first(), false, 'It broke the tests.', 'broken');
    expect($other->changeSets()->first())->reject_category->toBe('broken')->review_opened_at->not->toBeNull();

    // The spec was drafted by a person in readyItem; an agent's draft that a person rewrites counts as edited.
    $drafted = $factory->workItems()->create(['title' => 'Edited']);
    $ops->specDraft(Actor::agent($factory->lead()), $drafted, ['goal' => 'G.', 'criteria' => [['text' => 'x', 'kind' => 'check', 'check_name' => 'test']]]);
    expect($drafted->refresh())->spec_drafted_by->toBe('agent')->spec_edited->toBeFalse();
    $ops->specDraft(Actor::human($owner), $drafted, ['goal' => 'Better.', 'criteria' => [['text' => 'x', 'kind' => 'check', 'check_name' => 'test']]]);
    $ops->specApprove(Actor::human($owner), $drafted);
    expect($drafted->refresh())->spec_edited->toBeTrue()->spec_drafted_by->toBe('agent')->spec_approved_at->not->toBeNull()->spec_drafted_at->not->toBeNull();
});

test('the trial report reads the numbers from the runs, change sets and specs, and keeps itself as a page', function () {
    config(['factory.prices' => ['claude-cli/sonnet' => [2.00, 10.00]]]);
    [$owner, $factory] = devTeam();
    $ops = FactoryOperations::for($factory);
    // Two runs: one passes first time and is accepted, one needs a second round and is rejected as broken.
    $good = packaged($owner, $factory);
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$good->id}");
    $this->travel(3)->minutes();
    $ops->changeSetDecide(Actor::human($owner), $good->changeSets()->first(), true, null, null, 30);

    $bad = readyItem($owner, $factory);
    scripted([
        'plan' => ['text' => 'Plan.'],
        'implement-1' => ['calls' => [greet('hello', 'hi')]],
        'test-1' => ['text' => 'Ok.'],
        'implement-2' => ['calls' => [greet('hi', 'hello there')]],
        'review-2' => reviewer(),
    ]);
    app(StartWorkItemRun::class)->handle($bad, $owner);
    $ops->changeSetDecide(Actor::human($owner), $bad->refresh()->changeSets()->first(), false, 'It broke the page.', 'broken');

    $rows = collect(app(TrialReport::class)->metrics($factory, now()->subDay(), now()->addDay()))->keyBy('metric');
    expect($rows['Acceptance rate']['value'])->toBe('50%')->and($rows['Acceptance rate']['ok'])->toBeTrue()
        ->and($rows['First-pass rate']['value'])->toBe('50%')
        ->and($rows['Rounds per run']['value'])->toBe('1.5')
        ->and($rows['False pass']['value'])->toBe('50%')->and($rows['False pass']['ok'])->toBeFalse()
        ->and($rows['Person minutes per accepted item']['value'])->toBe('3.0 min')->and($rows['Person minutes per accepted item']['ok'])->toBeTrue();

    $this->artisan('factory:trial-report', ['factory' => $factory->id, '--from' => now()->subDay()->toDateString()])->expectsOutputToContain('| Acceptance rate | 50% |')->assertSuccessful();
    $this->artisan('factory:trial-report', ['factory' => $factory->id, '--from' => now()->subDay()->toDateString()])->assertSuccessful();
    expect($factory->pages()->where('title', 'like', 'Trial report %')->count())->toBe(1)
        ->and($factory->pages()->where('title', 'like', 'Trial report %')->value('html'))->toContain('<table>');
});

test('a scheduled prompt gets the last day\'s commits filled in, and what its agent drafts counts as the job\'s', function () {
    [$owner, $factory] = devTeam();
    $job = $factory->cronJobs()->create(['name' => 'Nightly triage', 'schedule' => '0 2 * * *', 'prompt' => "Look at these:\n{commits:24h}"]);
    $runtime = new ScriptedRuntime(['ai' => ['calls' => [['create_work_item', ['title' => 'Tidy the greeter', 'goal' => 'Greets.', 'criteria' => [['text' => 'Reads well', 'kind' => 'review']]]]], 'text' => 'Drafted one.']]);
    app()->instance(ClaudeCliRuntime::class, $runtime);

    app(CronRunner::class)->fire($job, '2026-11-26 02:00');

    $fired = $factory->workItems()->where('title', 'Scheduled: Nightly triage')->first();
    expect($fired->description)->toContain(' one')->not->toContain('{commits')
        ->and($runtime->prompts['ai'])->toContain('Look at these:');
    $draft = $factory->workItems()->where('title', 'Tidy the greeter')->first();
    expect($draft)->source->toBe('cron')->spec_status->toBe('draft')->spec_drafted_by->toBe('agent');
});

test('a factory over its daily budget fires no more scheduled jobs today, and says so once', function () {
    config(['factory.max_daily_cost_usd' => 1.00, 'factory.prices' => ['claude-cli/sonnet' => [2.00, 10.00]]]);
    [$owner, $factory] = devTeam();
    $item = $factory->workItems()->create(['title' => 'Spent']);
    $run = $item->runs()->create(['status' => 'completed', 'started_at' => now(), 'definition' => ['job' => 'code-change']]);
    $run->steps()->create(['step_key' => 'implement-1', 'type' => 'agent', 'status' => 'completed', 'input' => ['runtime' => 'claude-cli', 'model' => 'sonnet', 'usage' => ['input_tokens' => 0, 'output_tokens' => 200_000]]]);
    $job = $factory->cronJobs()->create(['name' => 'Hourly', 'schedule' => '0 * * * *', 'prompt' => 'Look around.']);

    expect(CronRunner::spentToday($factory))->toBe(2.0)
        ->and(app(CronRunner::class)->fire($job, '2026-11-26 10:00'))->toBeFalse()
        ->and(app(CronRunner::class)->fire($job, '2026-11-26 11:00'))->toBeFalse()
        ->and($factory->events()->where('kind', 'cron.paused')->count())->toBe(1)
        ->and($job->runs()->count())->toBe(0);
});

test('trial-start checks day 0 and adds the triage job and the Trial log once', function () {
    [$owner, $factory] = devTeam();

    $this->artisan('factory:trial-start', ['factory' => $factory->id, '--dry-run' => true])->expectsOutputToContain('checks missing')->expectsOutputToContain('notifications')->assertSuccessful();
    expect($factory->cronJobs()->where('name', 'Nightly triage')->count())->toBe(0);

    $this->artisan('factory:trial-start', ['factory' => $factory->id])->assertSuccessful();
    $this->artisan('factory:trial-start', ['factory' => $factory->id])->assertSuccessful();
    expect($factory->cronJobs()->where('name', 'Nightly triage')->value('schedule'))->toBe('0 2 * * *')
        ->and($factory->cronJobs()->where('name', 'Nightly triage')->value('prompt'))->toContain('{commits:24h}')
        ->and($factory->pages()->where('title', 'Trial log')->count())->toBe(1);
});

test('a planner that asks with an assumption goes ahead without waiting, later steps keep to it, and accepting settles it', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $runtime = scripted([
        'plan' => ['calls' => [['ask_person', ['question' => 'Warm or formal?', 'options' => ['warm', 'formal'], 'assume' => 'warm']]], 'text' => 'Plan, assuming warm.'],
        'implement-1' => ['calls' => [greet('hello', 'hello there')]],
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();
    $decision = Decision::query()->where('workflow_run_id', $run->id)->first();

    expect($run->status)->toBe('completed')->and($decision)->status->toBe('pending')->assumed->toBe('warm')
        ->and($run->steps()->where('status', 'waiting')->count())->toBe(0)
        ->and($runtime->prompts['implement-1'])->toContain('Assumed while the person has not answered')->toContain('Assumed: warm')
        ->and($runtime->prompts['plan'])->not->toContain('Assumed while');

    $url = "/api/v1/work-items/{$item->id}/change-set";
    Sanctum::actingAs($owner, ['*']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.assumptions.0.assumed', 'warm')->assertJsonPath('data.assumptions.0.status', 'pending')
        ->assertJsonPath('data.assumptions.0.differs', false);
    $this->postJson("{$url}/decide", ['decision' => 'accept'])->assertOk();

    expect($decision->refresh())->status->toBe('answered')->answer->toBe('warm')->answered_by_user_id->toBe($owner->id)
        ->and($factory->events()->where('kind', 'decision.answered')->where('subject', "decision:{$decision->id}")->exists())->toBeTrue();
});

test('an answer that differs from the assumption reaches the next step and shows on the review, and rejecting leaves the question open', function () {
    [$owner, $factory] = devTeam();
    $item = readyItem($owner, $factory);
    $runtime = scripted([
        'plan' => ['calls' => [['ask_person', ['question' => 'Warm or formal?', 'assume' => 'warm']]], 'text' => 'Plan.'],
        'implement-1' => function (Agent $agent, StepRun $step) use ($owner, $factory) {
            app(ToolExecutor::class)->execute(ToolRegistry::find('edit_file'), new ToolContext($agent->factoryInstance, $agent, stepRun: $step), greet('hello', 'hello there')[1]);
            // The person answers while the run is still going.
            FactoryOperations::for($factory)->decisionAnswer(Actor::human($owner), Decision::query()->where('workflow_run_id', $step->workflow_run_id)->firstOrFail(), 'formal');

            return 'Done.';
        },
        'test-1' => ['text' => 'Ok.'],
        'review-1' => reviewer(),
    ]);

    $run = app(StartWorkItemRun::class)->handle($item, $owner)->refresh();

    expect($run->status)->toBe('completed')
        ->and($runtime->prompts['test-1'])->toContain('A: formal')->toContain('went ahead with "warm"')->not->toContain('Assumed while');
    Sanctum::actingAs($owner, ['*']);
    $this->getJson("/api/v1/work-items/{$item->id}/change-set")->assertJsonPath('data.assumptions.0.differs', true)->assertJsonPath('data.assumptions.0.answer', 'formal');

    // A second question left unanswered stays open when the change is rejected: the person may still answer before a retry.
    $open = $factory->decisions()->create(['agent_id' => $factory->lead()->id, 'workflow_run_id' => $run->id, 'question' => 'Exclamation mark?', 'assumed' => 'no']);
    FactoryOperations::for($factory)->changeSetDecide(Actor::human($owner), $run->changeSet, false, 'Too formal.', 'wrong-approach');
    expect($open->refresh()->status)->toBe('pending');
});
