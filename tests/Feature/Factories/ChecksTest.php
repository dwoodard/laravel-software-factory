<?php

use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

/** @return array{0: User, 1: FactoryInstance} an owner and their factory, whose lead has the coding tools when asked and a project workspace */
function checkFactory(bool $tools = true): array
{
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);
    $factory = FactoryInstance::factory()->for($project, 'project')->create();
    $lead = $factory->createDefaultAgent();
    Workspace::for($project)->sync(sourceRepo('checks'));

    if ($tools) {
        foreach (ToolDefinition::query()->whereIn('name', ['list_checks', 'run_check'])->pluck('id') as $tool) {
            DB::table('factory_agent_tool')->insert(['agent_id' => $lead->id, 'tool_id' => $tool, 'enabled' => true]);
        }
    }

    return [$owner, $factory];
}

function check(FactoryInstance $factory, string $tool, array $input = []): array
{
    return app(ToolExecutor::class)->execute(ToolRegistry::find($tool), new ToolContext($factory, $factory->lead()), $input);
}

test('an owner sets the project commands, and a member who is not an owner cannot', function () {
    [$owner, $factory] = checkFactory();
    $member = grant($factory->project, User::factory()->create(), 'member');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/commands", ['commands' => ['setup' => 'composer install', 'test' => 'php artisan test --compact']])->assertSessionHasNoErrors();
    // MySQL stores JSON keys in its own order, so the commands are compared by name, not position.
    expect($factory->project->fresh()->commands)->toEqual(['setup' => 'composer install', 'test' => 'php artisan test --compact'])
        ->and($factory->events()->where('kind', 'checks.updated')->count())->toBe(1);

    // A name that is not given stays, and an empty command removes that one.
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/commands", ['commands' => ['test' => 'vendor/bin/pest', 'setup' => '']])->assertSessionHasNoErrors();
    expect($factory->project->fresh()->commands)->toBe(['test' => 'vendor/bin/pest']);

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('commands.test', 'vendor/bin/pest');

    $this->actingAs(User::query()->whereKeyNot($owner->id)->latest('id')->first())->patch("/factories/{$factory->uuid}/commands", ['commands' => ['test' => 'rm -rf /']])->assertForbidden();
    expect($factory->project->fresh()->commands)->toBe(['test' => 'vendor/bin/pest']);
    unset($member);
});

test('a command must be one short line, under a plain name, and there are at most six', function () {
    [$owner, $factory] = checkFactory();
    $patch = fn (array $commands) => $this->actingAs($owner)->patch("/factories/{$factory->uuid}/commands", ['commands' => $commands]);

    $patch(['test' => "php artisan test\nrm -rf ~"])->assertSessionHasErrors('commands');
    $patch(['Test!' => 'php artisan test'])->assertSessionHasErrors('commands');
    $patch(['test' => str_repeat('x', 501)])->assertSessionHasErrors('commands.test');
    $patch(['a' => 'x', 'b' => 'x', 'c' => 'x', 'd' => 'x', 'e' => 'x', 'f' => 'x', 'g' => 'x'])->assertSessionHasErrors('commands');
    expect($factory->project->fresh()->commands)->toBeNull();
});

test('an agent cannot set the commands', function () {
    [, $factory] = checkFactory();

    expect(fn () => FactoryOperations::for($factory)->checksUpdate(Actor::agent($factory->lead()), ['test' => 'whatever']))->toThrow(OperationException::class, 'Only a project owner');
    expect($factory->project->fresh()->commands)->toBeNull();
});

test('an agent runs the project\'s check in its working copy, with no approval, and only that command', function () {
    [$owner, $factory] = checkFactory();
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['setup' => 'echo installing > setup.log', 'test' => 'echo "ran $(ls | wc -l) things"; exit 3']);

    expect(check($factory, 'list_checks')['checks'])->toBe([['name' => 'setup', 'command' => 'echo installing > setup.log'], ['name' => 'test', 'command' => 'echo "ran $(ls | wc -l) things"; exit 3']]);

    $setup = check($factory, 'run_check', ['name' => 'setup']);
    expect($setup['exit_code'])->toBe(0)->and($setup['check'])->toBe('setup')->and(file_get_contents(WorkingCopy::for($factory)->root.'/setup.log'))->toContain('installing');

    // The run is in the working copy, not in the project's folder, and the exit code and output come back.
    $test = check($factory, 'run_check', ['name' => 'test']);
    expect($test['exit_code'])->toBe(3)->and($test['output'])->toContain('ran ')->and($test['timed_out'])->toBeFalse();

    // The owner wrote the command, so nobody was asked. The record says what ran.
    expect(ApprovalRequest::query()->count())->toBe(0)
        ->and($factory->events()->where('kind', 'check.ran')->count())->toBe(2)
        ->and(file_exists(Workspace::for($factory->project)->root.'/setup.log'))->toBeFalse();

    // Any other command is still bash, which still asks.
    expect(check($factory, 'run_check', ['name' => 'rm -rf /'])['error'])->toContain('No check is called')->and(ApprovalRequest::query()->count())->toBe(0);
});

test('a check with {arg} runs with one safe word, and refuses anything that could add a command', function () {
    [$owner, $factory] = checkFactory();
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['test-filter' => 'echo filter={arg}', 'test' => 'echo all']);

    $ran = check($factory, 'run_check', ['name' => 'test-filter', 'arg' => 'Tests\\Feature\\ChecksTest::it_works']);
    expect($ran['exit_code'])->toBe(0)->and($ran['output'])->toBe('filter=Tests\\Feature\\ChecksTest::it_works');

    foreach (['; rm -rf /', '`id`', '$(id)', 'two words', "a\nb", '--bootstrap=x', "it's", str_repeat('a', 121)] as $bad) {
        expect(check($factory, 'run_check', ['name' => 'test-filter', 'arg' => $bad]))->toHaveKey('error');
    }
    expect(check($factory, 'run_check', ['name' => 'test-filter'])['error'])->toContain('needs an argument')
        ->and(check($factory, 'run_check', ['name' => 'test', 'arg' => 'Foo'])['error'])->toContain('takes no argument')
        ->and($factory->events()->where('kind', 'check.ran')->count())->toBe(1);

    expect(fn () => FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['twice' => 'echo {arg} {arg}']))->toThrow(OperationException::class, 'once at most');
});

test('a check runs with the PHP that runs the server first on its PATH, and none of the server\'s environment', function () {
    [$owner, $factory] = checkFactory();
    putenv('FACTORY_TEST_SECRET=hunter2');
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['which' => 'command -v php; echo "secret=$FACTORY_TEST_SECRET"']);

    $ran = check($factory, 'run_check', ['name' => 'which']);
    putenv('FACTORY_TEST_SECRET');

    expect($ran['output'])->toStartWith(dirname(PHP_BINARY).'/')->toContain('secret=')->not->toContain('hunter2');
});

test('a check\'s output reaches the agent without colour codes', function () {
    [$owner, $factory] = checkFactory();
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['colour' => 'printf "\\033[32mgreen\\033[0m done"']);

    expect(check($factory, 'run_check', ['name' => 'colour'])['output'])->toBe('green done');
});

test('with no commands set an agent is told what to do, and an unknown name lists the real ones', function () {
    [$owner, $factory] = checkFactory();

    expect(check($factory, 'list_checks'))->toMatchArray(['checks' => []])->and(check($factory, 'run_check', ['name' => 'test'])['error'])->toContain('No checks are set')->toContain('Settings, Commands');

    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['test' => 'true']);
    expect(check($factory, 'run_check', ['name' => 'deploy'])['error'])->toContain('The checks are: test');
});

test('the check tools are off for every agent until a person switches them on', function () {
    [$owner, $factory] = checkFactory(tools: false);
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['test' => 'true']);

    expect(check($factory, 'run_check', ['name' => 'test'])['error'])->toContain('not enabled')
        ->and(check($factory, 'list_checks')['error'])->toContain('not enabled')
        ->and($factory->lead()->tools()->whereIn('name', ['list_checks', 'run_check'])->count())->toBe(0)
        ->and(WorkingCopy::for($factory)->exists())->toBeFalse();
});

test('the settings page tells a member the commands without letting them change them', function () {
    [$owner, $factory] = checkFactory();
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['test' => 'php artisan test']);
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');

    $this->actingAs($member)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('can.manage', false));
    $this->actingAs($member)->patch("/factories/{$factory->uuid}/commands", ['commands' => ['test' => 'x']])->assertForbidden();
    expect($factory->project->fresh()->commands)->toBe(['test' => 'php artisan test']);
});
