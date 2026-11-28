<?php

use App\Models\FactoryEvent;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Workspaces\GitHub;
use App\Workspaces\PullRequests;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Worktrees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.working_copies_path' => sys_get_temp_dir().'/factory-wc-'.uniqid()]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
    File::deleteDirectory((string) config('factory.working_copies_path'));
});

/** GitHub as the tests see it: the open pull requests it is given, and what was pushed and opened. Nothing leaves. */
function fakeGitHub(array $pulls = []): GitHub
{
    $github = new class($pulls) extends GitHub
    {
        public array $pushed = [];

        public array $opened = [];

        public function __construct(public array $pulls) {}

        public function pullRequests(string $checkout): array
        {
            return $this->pulls;
        }

        public function push(string $checkout, string $folder, string $branch): void
        {
            $this->pushed[] = ['folder' => $folder, 'branch' => $branch];
        }

        public function open(string $checkout, string $head, string $base, string $title, string $body): array
        {
            $this->opened[] = compact('head', 'base', 'title', 'body');

            return ['number' => 7, 'url' => 'https://github.com/o/ruckus/pull/7'];
        }
    };
    app()->instance(GitHub::class, $github);

    return $github;
}

function githubPull(string $branch, array $extra = []): array
{
    return $extra + ['number' => 3, 'title' => 'Roku health screen', 'url' => 'https://github.com/o/ruckus/pull/3', 'headRefName' => $branch, 'baseRefName' => 'main',
        'isDraft' => true, 'reviewDecision' => '', 'additions' => 12, 'deletions' => 1, 'updatedAt' => '2026-11-27T18:00:00Z', 'statusCheckRollup' => [],
        'files' => [['path' => 'roku_app/main.brs', 'additions' => 12, 'deletions' => 1]]];
}

test('a person opens a draft pull request from a member\'s worktree: its changes are committed to its branch, pushed, and aimed at the checkout\'s branch', function () {
    [$owner, $factory, $checkout] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    $github = fakeGitHub();
    $base = gitIn($checkout, 'rev-parse', '--abbrev-ref', 'HEAD');

    $pr = FactoryOperations::for($factory)->pullRequestOpen(Actor::human($owner), $designer);

    expect($pr)->toBe(['number' => 7, 'url' => 'https://github.com/o/ruckus/pull/7'])
        ->and($github->pushed)->toBe([['folder' => WorkingCopy::forAgent($designer)->root, 'branch' => 'factory/ruckus/designer']])
        ->and($github->opened[0]['head'])->toBe('factory/ruckus/designer')
        ->and($github->opened[0]['base'])->toBe($base)
        ->and($github->opened[0]['title'])->toBe('Designer: factory/ruckus/designer')
        ->and($github->opened[0]['body'])->toContain('`public/logo.svg` +1 -0')
        // The work is a commit on the member's branch; the person's checkout is untouched.
        ->and(gitIn($checkout, 'log', '-1', '--format=%s', 'factory/ruckus/designer'))->toBe('Designer: work from the factory')
        ->and(gitIn($checkout, 'status', '--porcelain'))->toBe('')
        ->and(WorkingCopy::forAgent($designer)->changes()['files'])->toBe([])
        ->and(FactoryEvent::query()->where('kind', 'pull-request.opened')->value('summary'))->toBe("Opened pull request #7 from factory/ruckus/designer into {$base}");
});

test('a member\'s single commit names the pull request', function () {
    [$owner, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    WorkingCopy::forAgent($designer)->commitAll('feat(brand): add the Ruckus logo');
    $github = fakeGitHub();

    FactoryOperations::for($factory)->pullRequestOpen(Actor::human($owner), $designer);

    expect($github->opened[0]['title'])->toBe('feat(brand): add the Ruckus logo');
});

test('an agent cannot open a pull request, and nothing is pushed', function () {
    [, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    $github = fakeGitHub();

    expect(fn () => FactoryOperations::for($factory)->pullRequestOpen(Actor::agent($factory->lead()), $designer))
        ->toThrow(OperationException::class, 'Only a person opens a pull request.')
        ->and($github->pushed)->toBe([]);
});

test('a pull request is refused for a member with no worktree, one that wrote nothing, and a branch that already has one', function () {
    [$owner, $factory] = worktreeFactory();
    $plain = equip($factory->agents()->create(['name' => 'Planner', 'handle' => 'planner', 'role' => 'member']), worktrees: false);
    $idle = equip($factory->agents()->create(['name' => 'Tester', 'handle' => 'tester', 'role' => 'member']));
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    $github = fakeGitHub([githubPull('factory/ruckus/designer')]);
    $ops = FactoryOperations::for($factory);

    expect(fn () => $ops->pullRequestOpen(Actor::human($owner), $plain))->toThrow(OperationException::class, 'Planner has no worktree')
        ->and(fn () => $ops->pullRequestOpen(Actor::human($owner), $idle))->toThrow(OperationException::class, 'Tester has not written anything yet.')
        ->and(fn () => $ops->pullRequestOpen(Actor::human($owner), $designer))->toThrow(OperationException::class, 'already has pull request #3')
        ->and($github->pushed)->toBe([]);
});

test('the pull requests listed are the factory\'s own agent branches, with their files linked to GitHub\'s diff, checks and review', function () {
    [, $factory] = worktreeFactory();
    fakeGitHub([
        githubPull('factory/ruckus/designer', ['reviewDecision' => 'CHANGES_REQUESTED', 'statusCheckRollup' => [['conclusion' => 'SUCCESS'], ['conclusion' => 'FAILURE']]]),
        githubPull('factory/other/designer', ['number' => 4]),
        githubPull('feature/by-hand', ['number' => 5]),
    ]);

    $rows = PullRequests::for($factory);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['number' => 3, 'handle' => 'designer', 'base' => 'main', 'draft' => true, 'review' => 'CHANGES_REQUESTED', 'checks' => 'failing', 'insertions' => 12])
        ->and($rows[0]['files'][0])->toBe(['path' => 'roku_app/main.brs', 'insertions' => 12, 'deletions' => 1,
            'url' => 'https://github.com/o/ruckus/pull/3/files#diff-'.hash('sha256', 'roku_app/main.brs')]);
});

test('a worktree row links its open pull request', function () {
    [, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    fakeGitHub([githubPull('factory/ruckus/designer')]);

    $row = collect(Worktrees::for($factory))->firstWhere('handle', 'designer');

    expect($row['pull_request'])->toBe(['number' => 3, 'url' => 'https://github.com/o/ruckus/pull/3']);
});

test('the owner opens a pull request from the client and a colleague who is not an owner cannot', function () {
    [$owner, $factory] = worktreeFactory();
    grant($factory->project, $colleague = User::factory()->create(), 'member');
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    $github = fakeGitHub();

    $this->actingAs($colleague)->post("/factories/{$factory->uuid}/team/designer/pull-request")->assertForbidden();
    expect($github->pushed)->toBe([]);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/team/designer/pull-request")->assertRedirect()->assertSessionHasNoErrors();
    expect($github->opened)->toHaveCount(1);
});

test('the GitHub repository is read from the origin, and a non-GitHub origin has none', function () {
    $checkout = sourceRepo('origin');
    $github = new GitHub;

    gitIn($checkout, 'remote', 'add', 'origin', 'git@github.com:dwoodard/ruckus.git');
    expect($github->repository($checkout))->toBe('dwoodard/ruckus');

    gitIn($checkout, 'remote', 'set-url', 'origin', 'https://github.com/dwoodard/ruckus');
    expect($github->repository($checkout))->toBe('dwoodard/ruckus');

    gitIn($checkout, 'remote', 'set-url', 'origin', 'https://gitlab.com/dwoodard/ruckus.git');
    expect($github->repository($checkout))->toBeNull()
        ->and($github->pullRequests($checkout))->toBe([]);
});

test('a worktree lists every file its branch changes against the checkout, committed or not', function () {
    [, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    WorkingCopy::forAgent($designer)->commitAll('feat(brand): logo');
    callTool('write_file', $designer, ['path' => 'public/mark.svg', 'content' => "<svg/>\n<g/>\n"]);
    fakeGitHub();

    $row = collect(Worktrees::for($factory))->firstWhere('handle', 'designer');

    expect(collect($row['changed'])->sortBy('path')->values()->all())->toBe([
        ['path' => 'public/logo.svg', 'insertions' => 1, 'deletions' => 0],
        ['path' => 'public/mark.svg', 'insertions' => 2, 'deletions' => 0],
    ])->and($row['files'])->toBe(2)->and($row['insertions'])->toBe(3);
});

test('a person reads one changed file\'s diff in a worktree, and not a file it did not change or another project\'s', function () {
    [$owner, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    fakeGitHub();
    $url = "/factories/{$factory->uuid}/team/designer/diff";

    $this->actingAs($owner)->getJson($url.'?path=public/logo.svg')->assertOk()
        ->assertJsonPath('path', 'public/logo.svg')
        ->assertJsonPath('truncated', false)
        ->assertJson(fn ($json) => $json->where('diff', fn ($diff) => str_contains($diff, '+<svg/>'))->etc());
    $this->actingAs($owner)->getJson($url.'?path=README.md')->assertNotFound();
    $this->actingAs($owner)->getJson($url.'?path=../../etc/passwd')->assertNotFound();
    $this->actingAs(User::factory()->create())->getJson($url.'?path=public/logo.svg')->assertNotFound();
});

test('a person opens a file from a worktree: pictures as pictures, text as text, never run, and nothing outside the copy', function () {
    [$owner, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg xmlns=\"http://www.w3.org/2000/svg\"><script>alert(1)</script></svg>\n"]);
    callTool('write_file', $designer, ['path' => 'app/Scene.brs', 'content' => "sub init()\nend sub\n"]);
    fakeGitHub();
    $root = (string) collect(Worktrees::for($factory))->firstWhere('handle', 'designer')['path'];
    file_put_contents("{$root}/public/logo.png", (string) base64_decode(PNG_1X1));
    file_put_contents("{$root}/public/blob.bin", "\x00\x01\x02binary");
    file_put_contents("{$root}/.env", 'APP_KEY=secret');
    symlink('/etc/hosts', "{$root}/public/hosts");
    $url = "/factories/{$factory->uuid}/team/designer/file?path=";
    $get = fn (string $path, ?User $as = null) => $this->actingAs($as ?? $owner)->get($url.urlencode($path));

    // An SVG is a picture, served so that its script can never run, even when opened on its own.
    $svg = $get('public/logo.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($svg->headers->get('Content-Security-Policy'))->toStartWith('sandbox;')->toContain("default-src 'none'");
    $get('public/logo.png')->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($get('app/Scene.brs')->assertOk()->headers->get('Content-Type'))->toStartWith('text/plain');
    expect($get('public/blob.bin')->assertOk()->headers->get('Content-Disposition'))->toStartWith('attachment');

    // Refused: secrets, links out of the copy, parent steps, dot-git, a missing file, and a person who cannot see the factory.
    $get('.env')->assertForbidden();
    $get('public/hosts')->assertForbidden();
    $get('../../etc/passwd')->assertForbidden();
    $get('.git/config')->assertForbidden();
    $get('public/gone.svg')->assertNotFound();
    $get('public/logo.svg', User::factory()->create())->assertNotFound();
});

test('a project owner edits a file in a worktree and saves it, unless it changed since they opened it', function () {
    [$owner, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'docs/roku.md', 'content' => str_repeat("A long line the person will cut.\n", 200)]);
    $copy = WorkingCopy::forAgent($designer);
    $url = "/factories/{$factory->uuid}/team/designer/file";
    $was = $this->actingAs($owner)->get($url.'?path=docs/roku.md')->assertOk()->headers->get('X-Content-Sha1');
    expect($was)->toBe(sha1_file("{$copy->root}/docs/roku.md"));

    // A person may cut most of a file: the check against a model sending a fragment is not for them.
    $this->actingAs($owner)->putJson($url, ['path' => 'docs/roku.md', 'content' => "# Roku\nShort now.\n", 'was' => $was])->assertOk()
        ->assertJsonPath('path', 'docs/roku.md')->assertJsonPath('sha1', sha1("# Roku\nShort now.\n"));
    expect(file_get_contents("{$copy->root}/docs/roku.md"))->toBe("# Roku\nShort now.\n")
        ->and($factory->events()->where('kind', 'worktree.edited')->latest('id')->value('summary'))->toContain('edited docs/roku.md in Designer');

    // Refused: an edit made from an older version, a member who is not an owner, a secret name, a path out of the copy, and an agent.
    $this->actingAs($owner)->putJson($url, ['path' => 'docs/roku.md', 'content' => 'mine', 'was' => $was])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'changed since you opened it'));
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $this->actingAs($member)->putJson($url, ['path' => 'docs/roku.md', 'content' => 'x', 'was' => sha1("# Roku\nShort now.\n")])->assertForbidden();
    file_put_contents("{$copy->root}/.env", 'APP_KEY=secret');
    $this->actingAs($owner)->putJson($url, ['path' => '.env', 'content' => 'x', 'was' => sha1('APP_KEY=secret')])->assertForbidden();
    $this->actingAs($owner)->putJson($url, ['path' => '../outside.txt', 'content' => 'x', 'was' => str_repeat('0', 40)])->assertForbidden();
    expect(fn () => FactoryOperations::for($factory)->worktreeFileSave(Actor::agent($designer), $designer, 'docs/roku.md', 'x', sha1("# Roku\nShort now.\n")))
        ->toThrow(OperationException::class, 'Only a person edits');
    expect(file_get_contents("{$copy->root}/docs/roku.md"))->toBe("# Roku\nShort now.\n")->and(file_get_contents("{$copy->root}/.env"))->toBe('APP_KEY=secret');
});

test('reading a worktree\'s changes never takes its index lock, and leaves its index as it was', function () {
    [, $factory] = worktreeFactory();
    $designer = equip($factory->agents()->create(['name' => 'Designer', 'handle' => 'designer', 'role' => 'member']));
    callTool('write_file', $designer, ['path' => 'public/logo.svg', 'content' => "<svg/>\n"]);
    $copy = WorkingCopy::forAgent($designer);
    // A file made outside the tools, as a script an agent runs would: git has not been told about it.
    file_put_contents("{$copy->root}/public/notes.txt", "one\ntwo\n");
    $index = gitIn($copy->root, 'rev-parse', '--path-format=absolute', '--git-path', 'index');
    $before = gitIn($copy->root, 'ls-files');

    // An agent's git command holds the lock while a person loads the page.
    touch("{$index}.lock");
    try {
        $paths = array_column($copy->changes()['files'] ?? [], 'path');
        expect($paths)->toContain('public/logo.svg', 'public/notes.txt')
            ->and($copy->diff(path: 'public/notes.txt')['diff'])->toContain('+two')
            ->and($copy->changesPatch())->toContain('public/notes.txt')
            ->and(array_column($copy->filesSince('HEAD'), 'path'))->toContain('public/notes.txt');
    } finally {
        @unlink("{$index}.lock");
    }

    // The agent's own index is untouched: the new file is still unknown to git there.
    expect(gitIn($copy->root, 'ls-files'))->toBe($before)->not->toContain('notes.txt');
});
