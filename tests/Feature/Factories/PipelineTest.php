<?php

use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Services\AgentToolServer;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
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
    $item = $factory->workItems()->create(['title' => 'Change '.uniqid()]);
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
