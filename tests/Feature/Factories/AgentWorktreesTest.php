<?php

use App\Agents\FactoryAgent;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Services\AgentRuntimes\ClaudeCliRuntime;
use App\Services\AgentRuntimes\CliRuntime;
use App\Workspaces\SiteUrls;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Worktrees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

test('an agent with the Worktrees harness writes in a worktree of the person\'s checkout, on its own branch, and the checkout\'s files do not change', function () {
    [, $factory, $checkout] = worktreeFactory();
    $lead = equip($factory->lead());

    $made = callTool('write_file', $lead, ['path' => 'app/Farewell.php', 'content' => "<?php\n\nreturn 'bye';\n"]);
    $copy = WorkingCopy::forAgent($lead);

    expect($made['created'])->toBeTrue()
        ->and($copy->isWorktree())->toBeTrue()
        ->and($copy->root)->toBe(WorkingCopy::base()."/agents/{$factory->id}/{$lead->id}")
        ->and($copy->currentBranch())->toBe('factory/ruckus/lead')
        ->and(file_get_contents($copy->root.'/app/Farewell.php'))->toContain("'bye'")
        // The person's files and branch are as they were; only the branch was added to their repository.
        ->and(file_exists($checkout.'/app/Farewell.php'))->toBeFalse()
        ->and(gitIn($checkout, 'status', '--porcelain'))->toBe('')
        ->and(gitIn($checkout, 'branch', '--list', 'factory/ruckus/lead'))->toContain('factory/ruckus/lead')
        // The read tools read the agent's own copy, and the factory's shared copy was never made.
        ->and(json_encode(callTool('read_file', $lead, ['path' => 'app/Farewell.php'])))->toContain('bye')
        ->and(WorkingCopy::for($factory)->exists())->toBeFalse();
});

test('two agents with worktrees never see each other\'s files', function () {
    [, $factory] = worktreeFactory();
    $lead = equip($factory->lead());
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));

    callTool('write_file', $lead, ['path' => 'routes/web.php', 'content' => "lead\n"]);
    callTool('write_file', $dev, ['path' => 'routes/web.php', 'content' => "developer\n"]);

    expect(file_get_contents(WorkingCopy::forAgent($lead)->root.'/routes/web.php'))->toBe("lead\n")
        ->and(file_get_contents(WorkingCopy::forAgent($dev)->root.'/routes/web.php'))->toBe("developer\n")
        ->and(WorkingCopy::forAgent($dev)->currentBranch())->toBe('factory/ruckus/developer');
});

test('an agent without the Worktrees harness keeps working in the factory\'s shared copy', function () {
    [, $factory] = worktreeFactory();
    $lead = equip($factory->lead(), worktrees: false);

    callTool('write_file', $lead, ['path' => 'shared.txt', 'content' => "x\n"]);

    expect($lead->worksInOwnCopy())->toBeFalse()
        ->and(file_exists(WorkingCopy::for($factory)->root.'/shared.txt'))->toBeTrue()
        ->and(WorkingCopy::forAgent($lead)->exists())->toBeFalse();
});

test('without a folder on this machine an agent\'s copy is a clone of the workspace, with no link', function () {
    [, $factory] = worktreeFactory(followsFolder: false);
    $lead = equip($factory->lead());

    callTool('write_file', $lead, ['path' => 'a.txt', 'content' => "a\n"]);
    $copy = WorkingCopy::forAgent($lead);
    $row = collect(Worktrees::for($factory))->firstWhere('handle', 'lead');

    expect($copy->exists())->toBeTrue()->and($copy->isWorktree())->toBeFalse()
        ->and($copy->currentBranch())->toBe('factory/ruckus/lead')
        ->and(collect(Worktrees::for($factory))->firstWhere('kind', 'checkout'))->toBeNull()
        ->and($row['url'])->toBeNull()->and($row['files'])->toBe(1);
});

test('removing an agent commits its work to its branch and takes the worktree off the checkout', function () {
    [, $factory, $checkout] = worktreeFactory();
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));
    callTool('write_file', $dev, ['path' => 'kept.txt', 'content' => "kept\n"]);
    $root = WorkingCopy::forAgent($dev)->root;

    $dev->delete();

    expect(is_dir($root))->toBeFalse()
        ->and(gitIn($checkout, 'worktree', 'list'))->not->toContain($root)
        ->and(gitIn($checkout, 'show', 'factory/ruckus/developer:kept.txt'))->toBe('kept');
});

test('deleting a factory removes its agents\' worktrees and leaves their branches', function () {
    [, $factory, $checkout] = worktreeFactory();
    $lead = equip($factory->lead());
    callTool('write_file', $lead, ['path' => 'kept.txt', 'content' => "kept\n"]);
    $root = WorkingCopy::forAgent($lead)->root;

    $factory->delete();

    expect(is_dir($root))->toBeFalse()
        ->and(gitIn($checkout, 'show', 'factory/ruckus/lead:kept.txt'))->toBe('kept');
});

test('list_worktrees shows the person\'s checkout first and each agent\'s branch, and is refused to an agent without it', function () {
    [, $factory, $checkout] = worktreeFactory();
    $lead = equip($factory->lead());
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']), worktrees: false);
    callTool('write_file', $lead, ['path' => 'a.txt', 'content' => "a\n"]);

    $rows = callTool('list_worktrees', $lead, [])['worktrees'];

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['kind'])->toBe('checkout')->and($rows[0]['branch'])->toBe(gitIn($checkout, 'rev-parse', '--abbrev-ref', 'HEAD'))
        ->and($rows[1])->toMatchArray(['kind' => 'agent', 'handle' => 'lead', 'made' => true, 'branch' => 'factory/ruckus/lead', 'files' => 1, 'url' => null])
        ->and($rows[1])->not->toHaveKey('path')
        ->and(callTool('list_worktrees', $dev, [])['error'])->toContain('not enabled');
});

test('the links come from Flock\'s tables, folders with spaces included, and there are none without Flock', function () {
    $table = <<<'TXT'
    SITE                      BRANCH                       URL                                    DATABASE    PATH
    ruckus                    factory/ruckus/lead          http://factory-ruckus-lead.ruckus.test the site's  /tmp/Application Support/agents/1/2
    TXT;
    expect(SiteUrls::parse($table))->toBe(['/tmp/Application Support/agents/1/2' => 'http://factory-ruckus-lead.ruckus.test'])
        ->and(SiteUrls::for('/tmp/Application Support/agents/1/2'))->toBeNull();

    $flock = sys_get_temp_dir().'/flock-'.uniqid();
    file_put_contents($flock, "#!/bin/sh\n");
    chmod($flock, 0755);
    config(['factory.flock_binary' => $flock]);
    Process::fake([
        "'{$flock}' 'sites'" => Process::result("SITE  PHP  URL                PATH\nruckus  8.5  https://ruckus.test  public (detected)  /tmp/sites/ruckus\n"),
        '*' => Process::result(''),
    ]);

    expect(SiteUrls::for('/tmp/sites/ruckus'))->toBe('https://ruckus.test');
    @unlink($flock);
});

test('the factory page lists the worktrees for an agent with the harness and nothing for one without', function () {
    [$owner, $factory] = worktreeFactory();
    $lead = equip($factory->lead());
    callTool('write_file', $lead, ['path' => 'a.txt', 'content' => "a\n"]);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertOk()
        ->assertInertia(fn ($page) => $page->has('worktrees', 2)->where('worktrees.0.kind', 'checkout')->where('worktrees.1.branch', 'factory/ruckus/lead'));

    DB::table('factory_agent_tool')->where('agent_id', $lead->id)->delete();
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertOk()->assertInertia(fn ($page) => $page->has('worktrees', 0));
});

test('a member that writes code is told about its own worktree, a lead about its team\'s, and an agent without the harness nothing', function () {
    [, $factory, $checkout] = worktreeFactory();
    $lead = equip($factory->lead());
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));
    $plain = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'planner']), worktrees: false);
    $main = gitIn($checkout, 'rev-parse', '--abbrev-ref', 'HEAD');

    expect($dev->worktreeRules())->toContain('on branch factory/ruckus/developer')->toContain("Never merge, push or change {$main}")
        ->not->toContain('Your team\'s code work')
        ->and($lead->worktreeRules())->toContain('Your team\'s code work')->toContain('give it list_worktrees with update_team_member')
        ->and($plain->worktreeRules())->toBe('')
        ->and(collect(FactoryAgent::sections($dev))->firstWhere('key', 'worktrees')['text'])->toBe($dev->worktreeRules())
        ->and(collect(FactoryAgent::sections($plain))->firstWhere('key', 'worktrees'))->toBeNull();

    // A CLI agent is told with every message, so a session resumed from before it had the harness learns it too.
    $dev->update(['runtime' => 'claude-cli', 'model' => 'haiku']);
    $plain->update(['runtime' => 'claude-cli', 'model' => 'haiku']);
    $runtime = app(ClaudeCliRuntime::class);
    $sent = fn (Agent $a) => (new ReflectionMethod(CliRuntime::class, 'withTeam'))->invoke($runtime, $a->fresh(), 'Fix the route.');
    expect($sent($dev))->toContain('on branch factory/ruckus/developer')->toEndWith("\n\nFix the route.")
        ->and($sent($plain))->not->toContain('worktree');
});

test('a lead that only lists worktrees gets none of its own, and is still told how to run its team on them', function () {
    [, $factory] = worktreeFactory();
    $lead = $factory->lead();
    $id = ToolDefinition::query()->where('name', 'list_worktrees')->value('id');
    DB::table('factory_agent_tool')->insert(['agent_id' => $lead->id, 'tool_id' => $id, 'enabled' => true]);
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));
    callTool('write_file', $dev, ['path' => 'a.txt', 'content' => "a\n"]);

    callTool('show_diff', $lead, []);

    expect($lead->hasWorktrees())->toBeTrue()->and($lead->worksInOwnCopy())->toBeFalse()
        ->and(WorkingCopy::forAgent($lead)->exists())->toBeFalse()
        ->and(WorkingCopy::forContext($factory, null, $lead)->root)->toBe(WorkingCopy::for($factory)->root)
        ->and(collect(Worktrees::for($factory))->pluck('handle')->all())->toBe([null, 'developer'])
        ->and($lead->worktreeRules())->toContain('Your team\'s code work')->not->toContain('You write code in a git worktree');
});

test('a dev team starts with its developer and tester on worktrees and its lead listing them', function () {
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create(['name' => 'Dev']);
    $factory->createDefaultAgent();
    FactoryOperations::for($factory)->templateApply(Actor::human($owner), 'dev-team');
    $agents = $factory->refresh()->agents()->get()->keyBy('name');

    expect($agents['Developer']->worksInOwnCopy())->toBeTrue()
        ->and($agents['Tester']->worksInOwnCopy())->toBeTrue()
        ->and($agents['Lead']->hasWorktrees())->toBeTrue()->and($agents['Lead']->worksInOwnCopy())->toBeFalse()
        ->and($agents->first(fn (Agent $a) => $a->duty === 'reviewer')?->hasWorktrees())->toBeFalse();
});

/** Switch more tools on for an agent, such as the read tools every agent starts with in a real factory. */
function grantTools(Agent $agent, string ...$names): Agent
{
    foreach (ToolDefinition::query()->whereIn('name', $names)->pluck('id') as $tool) {
        DB::table('factory_agent_tool')->insertOrIgnore(['agent_id' => $agent->id, 'tool_id' => $tool, 'enabled' => true]);
    }

    return $agent;
}

/** A tester with the coding tools, the read tools, the Worktrees harness and merge_teammate_branch. */
function tester(FactoryInstance $factory): Agent
{
    return grantTools(equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'tester'])), 'merge_teammate_branch', 'show_diff', 'read_file', 'list_files', 'search_files');
}

test('a tester reads a teammate\'s worktree as it is, brings in its committed branch, and is told what stayed behind', function () {
    [, $factory, $checkout] = worktreeFactory();
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));
    $tester = tester($factory);
    callTool('write_file', $dev, ['path' => 'routes/brand.php', 'content' => "<?php // brand\n"]);
    WorkingCopy::forAgent($dev)->commitAll('Brand route');
    callTool('write_file', $dev, ['path' => 'draft.txt', 'content' => "not yet\n"]);
    callTool('write_file', $tester, ['path' => 'tests/BrandTest.php', 'content' => "<?php // test\n"]);

    // Reading: committed and uncommitted, against the person's checkout branch, without changing the developer's worktree.
    $diff = callTool('show_diff', $tester, ['worktree' => 'developer']);
    expect($diff['branch'])->toBe('factory/ruckus/developer')
        ->and(array_column($diff['files'], 'path'))->toContain('routes/brand.php', 'draft.txt')
        ->and(json_encode(callTool('read_file', $tester, ['path' => 'draft.txt', 'worktree' => 'developer'])))->toContain('not yet')
        ->and(json_encode(callTool('list_files', $tester, ['worktree' => 'developer'])))->toContain('routes');

    // Uncommitted work is not brought along by accident: the tester commits what it means to keep first.
    expect(callTool('merge_teammate_branch', $tester, ['member' => 'developer'])['error'])->toContain('uncommitted changes')
        ->and(gitIn(WorkingCopy::forAgent($tester)->root, 'log', '--oneline'))->not->toContain('Brand route');
    callTool('commit_work', $tester, ['message' => 'test: brand']);
    $merged = callTool('merge_teammate_branch', $tester, ['member' => 'developer']);
    $mine = WorkingCopy::forAgent($tester)->root;

    expect($merged['branch'])->toBe('factory/ruckus/developer')
        ->and($merged['commits'])->toHaveCount(1)->and($merged['commits'][0])->toContain('Brand route')
        ->and($merged['not_brought'])->toBe(['draft.txt'])
        ->and(file_exists("{$mine}/routes/brand.php"))->toBeTrue()->and(file_exists("{$mine}/draft.txt"))->toBeFalse()
        // The tester's own test was kept, as it committed it.
        ->and(file_exists("{$mine}/tests/BrandTest.php"))->toBeTrue()->and(gitIn($mine, 'status', '--porcelain'))->toBe('')
        // The developer's worktree and the person's checkout are as they were.
        ->and(file_get_contents(WorkingCopy::forAgent($dev)->root.'/draft.txt'))->toBe("not yet\n")
        ->and(gitIn($checkout, 'status', '--porcelain'))->toBe('')
        ->and($factory->events()->where('kind', 'worktree.merged')->exists())->toBeTrue()
        ->and($tester->worktreeRules())->toContain("You can check a teammate's work")
        ->and($dev->worktreeRules())->not->toContain("You can check a teammate's work");
});

test('a clash changes nothing, and reading or merging is refused without the harness, for a stranger or for oneself', function () {
    [, $factory] = worktreeFactory();
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));
    $tester = tester($factory);
    $plain = grantTools(equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'planner']), worktrees: false), 'read_file');
    callTool('write_file', $dev, ['path' => 'README.md', 'content' => "dev\n"]);
    WorkingCopy::forAgent($dev)->commitAll('Dev readme');
    callTool('write_file', $tester, ['path' => 'README.md', 'content' => "tester\n"]);
    callTool('commit_work', $tester, ['message' => 'Tester readme']);
    $before = WorkingCopy::forAgent($tester)->head();

    $clash = callTool('merge_teammate_branch', $tester, ['member' => 'developer']);
    expect($clash['error'])->toContain('does not merge cleanly')->toContain('README.md')
        ->and(file_get_contents(WorkingCopy::forAgent($tester)->root.'/README.md'))->toBe("tester\n")
        ->and(gitIn(WorkingCopy::forAgent($tester)->root, 'status', '--porcelain'))->toBe('')
        ->and(WorkingCopy::forAgent($tester)->head())->toBe($before);

    expect(callTool('read_file', $plain, ['path' => 'README.md', 'worktree' => 'developer'])['error'])->toContain('Worktrees harness')
        ->and(callTool('show_diff', $tester, ['worktree' => 'nobody'])['error'])->toContain('No teammate')
        ->and(callTool('merge_teammate_branch', $tester, ['member' => 'tester'])['error'])->toContain('your own worktree')
        ->and(callTool('merge_teammate_branch', $plain, ['member' => 'developer'])['error'])->toContain('not enabled');
});

test('a worktree shows only its own work when the person\'s checkout has moved on since it started', function () {
    [, $factory, $checkout] = worktreeFactory();
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));
    callTool('write_file', $dev, ['path' => 'mine.txt', 'content' => "mine\n"]);
    WorkingCopy::forAgent($dev)->commitAll('Developer work');

    // The person commits on their branch after the member started.
    file_put_contents("{$checkout}/theirs.txt", "theirs\n");
    foreach ([['add', 'theirs.txt'], ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'Person work']] as $args) {
        expect(Process::path($checkout)->run(['git', ...$args])->successful())->toBeTrue();
    }

    $row = collect(Worktrees::for($factory))->firstWhere('handle', 'developer');
    $diff = WorkingCopy::forAgent($dev)->diff(Worktrees::base($factory));

    expect(array_column($diff['files'], 'path'))->toBe(['mine.txt'])
        ->and($diff['diff'])->not->toContain('theirs')
        ->and($row['files'])->toBe(1);
});

test('a member commits its own worktree without asking, secrets left out, and an agent with no worktree of its own cannot', function () {
    [, $factory, $checkout] = worktreeFactory();
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer']));
    callTool('write_file', $dev, ['path' => 'routes/ping.php', 'content' => "<?php // ping\n"]);
    $root = WorkingCopy::forAgent($dev)->root;
    file_put_contents("{$root}/.env.local", "SECRET=1\n");

    $done = callTool('commit_work', $dev, ['message' => 'feat(health): add the ping route']);

    expect($done)->not->toHaveKey('error')->and($done['branch'])->toBe('factory/ruckus/developer')
        ->and(gitIn($checkout, 'log', '-1', '--format=%s', 'factory/ruckus/developer'))->toBe('feat(health): add the ping route')
        ->and(gitIn($checkout, 'show', '--name-only', '--format=', 'factory/ruckus/developer'))->toContain('routes/ping.php')->not->toContain('.env.local')
        ->and(ApprovalRequest::query()->count())->toBe(0)
        ->and($factory->events()->where('kind', 'code.committed')->exists())->toBeTrue()
        ->and(callTool('commit_work', $dev, ['message' => 'again'])['error'])->toContain('Nothing has changed');

    $lead = equip($factory->lead(), worktrees: false);
    expect(callTool('commit_work', $lead, ['message' => 'x'])['error'])->toContain('no worktree of your own');
});

test('a row says when its commits are a teammate\'s, brought in to check them, and counts only its own work as its own', function () {
    [, $factory] = worktreeFactory();
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'name' => 'Developer', 'handle' => 'developer']));
    $tester = tester($factory);
    callTool('write_file', $dev, ['path' => 'routes/ping.php', 'content' => "<?php // ping\n"]);
    callTool('commit_work', $dev, ['message' => 'feat: ping']);
    callTool('write_file', $tester, ['path' => 'tests/PingTest.php', 'content' => "<?php // test\n"]);
    callTool('commit_work', $tester, ['message' => 'test: ping']);
    callTool('merge_teammate_branch', $tester, ['member' => 'developer']);

    $rows = collect(Worktrees::for($factory))->keyBy('handle');
    expect($rows['developer']['own_commits'])->toBe(1)->and($rows['developer']['brought'])->toBe([])
        ->and($rows['tester']['own_commits'])->toBe(1)
        ->and($rows['tester']['brought'])->toBe([['from' => 'Developer', 'commits' => 1]])
        ->and($rows['tester']['uncommitted'])->toBe(0);
});

/** A factory whose lead may ask to merge, with a developer that committed work on its branch. */
function mergeSetup(string $test = 'true'): array
{
    [$owner, $factory, $checkout] = worktreeFactory();
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['test' => $test]);
    $lead = grantTools($factory->lead(), 'merge_to_main', 'list_worktrees');
    $dev = equip(Agent::factory()->create(['factory_id' => $factory->id, 'name' => 'Developer', 'handle' => 'developer']));
    callTool('write_file', $dev, ['path' => 'routes/ping.php', 'content' => "<?php // ping\n"]);
    callTool('commit_work', $dev, ['message' => 'feat: ping route']);

    return [$owner, $factory, $checkout, $lead, $dev];
}

test('the lead asks to merge a member\'s branch, the person approves the exact merge, and main fast-forwards to it', function () {
    [$owner, $factory, $checkout, $lead, $dev] = mergeSetup();
    $before = gitIn($checkout, 'rev-parse', 'HEAD');

    $asked = callTool('merge_to_main', $lead, ['member' => 'developer']);
    $approval = ApprovalRequest::query()->findOrFail($asked['approval_id']);
    expect($asked['approval_required'])->toBeTrue()->and(gitIn($checkout, 'rev-parse', 'HEAD'))->toBe($before)
        ->and($approval->summary)->toContain("Merge Developer's branch factory/ruckus/developer into")
        ->and(implode("\n", $approval->requested_action['items']))->toContain('feat: ping route')->toContain('routes/ping.php');

    FactoryOperations::for($factory)->decideApproval(Actor::human($owner), $approval, true);
    $merged = callTool('merge_to_main', $lead, ['member' => 'developer']);

    $tip = gitIn(WorkingCopy::forAgent($dev)->root, 'rev-parse', 'HEAD');
    expect($merged)->not->toHaveKey('error')->and($merged['tested'])->toBeTrue()
        ->and(gitIn($checkout, 'rev-parse', 'HEAD'))->toBe($tip)->and(file_exists("{$checkout}/routes/ping.php"))->toBeTrue()
        ->and($merged['undo'])->toContain("reset --keep {$before}")
        ->and($factory->events()->where('kind', 'main.merged')->exists())->toBeTrue()
        // The yes was for one merge: there is nothing left to merge now.
        ->and(callTool('merge_to_main', $lead, ['member' => 'developer'])['error'])->toContain('nothing that');
});

test('a merge is refused, and main left alone, when the branch is behind, uncommitted, the checkout is dirty, the test fails, or a member asks', function () {
    [$owner, $factory, $checkout, $lead, $dev] = mergeSetup('false');
    $before = gitIn($checkout, 'rev-parse', 'HEAD');

    // A member cannot ask, and uncommitted work in the member's worktree is sent back.
    expect(callTool('merge_to_main', grantTools($dev, 'merge_to_main'), ['member' => 'developer'])['error'])->toContain('Only the lead');
    file_put_contents(WorkingCopy::forAgent($dev)->root.'/draft.txt', "x\n");
    expect(callTool('merge_to_main', $lead, ['member' => 'developer'])['error'])->toContain('uncommitted changes');
    unlink(WorkingCopy::forAgent($dev)->root.'/draft.txt');

    // Approved, but the test check fails on the branch: nothing is merged.
    $asked = callTool('merge_to_main', $lead, ['member' => 'developer']);
    FactoryOperations::for($factory)->decideApproval(Actor::human($owner), ApprovalRequest::query()->findOrFail($asked['approval_id']), true);
    expect(callTool('merge_to_main', $lead, ['member' => 'developer'])['error'])->toContain('test check failed')
        ->and(gitIn($checkout, 'rev-parse', 'HEAD'))->toBe($before);

    // A dirty checkout is not touched.
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), ['test' => 'true']);
    $asked = callTool('merge_to_main', $lead, ['member' => 'developer']);
    FactoryOperations::for($factory)->decideApproval(Actor::human($owner), ApprovalRequest::query()->findOrFail($asked['approval_id']), true);
    file_put_contents("{$checkout}/README.md", "changed by the person\n");
    expect(callTool('merge_to_main', $lead, ['member' => 'developer'])['error'])->toContain('uncommitted changes')
        ->and(gitIn($checkout, 'rev-parse', 'HEAD'))->toBe($before);
    gitIn($checkout, 'checkout', '--', 'README.md');

    // The person committed on main after the member started: the member syncs first.
    file_put_contents("{$checkout}/theirs.txt", "theirs\n");
    gitIn($checkout, 'add', 'theirs.txt');
    gitIn($checkout, '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', 'Person work');
    expect(callTool('merge_to_main', $lead, ['member' => 'developer'])['error'])->toContain('run the sync-main check');
});

test('a check the owner marks checkout: runs in their checkout with its .env, and any other in the agent\'s own worktree', function () {
    [$owner, $factory, $checkout] = worktreeFactory();
    file_put_contents("{$checkout}/.env", "ROKU_IP=192.168.68.2\n");
    $dev = grantTools(equip(Agent::factory()->create(['factory_id' => $factory->id, 'handle' => 'developer'])), 'run_check', 'list_checks');
    putenv('FACTORY_SERVER_SECRET=hunter2');
    FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), [
        'where' => 'pwd',
        'deploy' => 'checkout: pwd && grep ROKU_IP .env && echo "server=[$FACTORY_SERVER_SECRET]" && echo "copy=[$FACTORY_COPY]"',
    ]);

    $here = callTool('run_check', $dev, ['name' => 'deploy']);
    expect($here['exit_code'])->toBe(0)->and($here['output'])->toContain((string) realpath($checkout))->toContain('ROKU_IP=192.168.68.2')
        ->and($here['output'])->toContain('server=[]')->toContain('copy=['.WorkingCopy::forAgent($dev)->root.']')
        ->and($factory->events()->where('kind', 'check.ran')->latest('id')->value('summary'))->toContain('in the checkout');
    expect(callTool('run_check', $dev, ['name' => 'where'])['output'])->toContain((string) realpath(WorkingCopy::forAgent($dev)->root));
    putenv('FACTORY_SERVER_SECRET');

    // At most ten checks, and a checkout: check only where the project has a checkout here.
    expect(fn () => FactoryOperations::for($factory)->checksUpdate(Actor::human($owner), array_combine(array_map(fn ($i) => "c{$i}", range(1, 9)), array_fill(0, 9, 'true'))))
        ->toThrow(OperationException::class, 'at most 10');
    [$owner2, $remote] = worktreeFactory(followsFolder: false);
    expect(fn () => FactoryOperations::for($remote)->checksUpdate(Actor::human($owner2), ['deploy' => 'checkout: just roku-deploy']))
        ->toThrow(OperationException::class, 'has none');
});
