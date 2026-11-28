<?php

use App\Agents\FactoryAgent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Workspaces\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Cache::flush();
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.admin_emails' => ['boss@example.com'], 'factory.workspace_refresh_seconds' => 300]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
});

/** Commit a new file to a source repository, as new work on the project would be. */
function commitTo(string $source, string $file): void
{
    file_put_contents("{$source}/{$file}", "{$file}\n");
    Process::path($source)->run(['git', 'add', '-A']);
    Process::path($source)->run(['git', '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '-m', $file]);
}

/** Make the copy look as old as a copy that was last fetched a day ago. */
function ageWorkspace(Workspace $workspace): void
{
    touch($workspace->root.'/.git/factory-synced-at', time() - 86400);
}

test('an administrator registers the folder a project is in, and anyone else cannot', function () {
    $folder = sourceRepo('registered');
    $admin = User::factory()->create(['email' => 'boss@example.com']);
    Sanctum::actingAs($admin, ['*']);

    $made = $this->postJson('/api/v1/projects/register', ['name' => 'Goal', 'repository_url' => 'git@github.com:a/goal.git', 'local_path' => $folder])->assertCreated();
    $project = Project::query()->where('uuid', $made->json('data.uuid'))->firstOrFail();
    expect($project->local_path)->toBe(realpath($folder))->and($project->workspaceSource())->toBe(realpath($folder));

    // Registering again from another folder moves the project there.
    $other = sourceRepo('moved');
    $this->postJson('/api/v1/projects/register', ['name' => 'Goal', 'uuid' => $made->json('data.uuid'), 'local_path' => $other])->assertOk();
    expect($project->fresh()->local_path)->toBe(realpath($other));

    // An owner who is not an administrator can name a path all they like: it is ignored, and the URL stays the source.
    Sanctum::actingAs(User::factory()->create(), ['*']);
    $theirs = $this->postJson('/api/v1/projects/register', ['name' => 'Theirs', 'repository_url' => 'git@github.com:a/theirs.git', 'local_path' => $folder])->assertCreated();
    $mine = Project::query()->where('uuid', $theirs->json('data.uuid'))->firstOrFail();
    expect($mine->local_path)->toBeNull()->and($mine->workspaceSource())->toBe('git@github.com:a/theirs.git');
});

test('a path that is not a git checkout on the server is refused for an administrator', function () {
    Sanctum::actingAs(User::factory()->create(['email' => 'boss@example.com']), ['*']);

    $this->postJson('/api/v1/projects/register', ['name' => 'Goal', 'local_path' => '/definitely/not/here'])->assertUnprocessable()->assertJsonValidationErrors('local_path');
    $this->postJson('/api/v1/projects/register', ['name' => 'Goal', 'local_path' => 'relative/path'])->assertUnprocessable();
    $this->postJson('/api/v1/projects/register', ['name' => 'Goal', 'local_path' => sys_get_temp_dir()])->assertUnprocessable();
    expect(Project::query()->count())->toBe(0);
});

test('the source falls back to the URL when the folder is gone', function () {
    $folder = sourceRepo('gone');
    $project = Project::factory()->create(['repository_url' => 'git@github.com:a/p.git', 'local_path' => $folder]);
    expect($project->workspaceSource())->toBe($folder);

    File::deleteDirectory($folder);
    expect($project->workspaceSource())->toBe('git@github.com:a/p.git')
        ->and(Project::factory()->create(['repository_url' => null, 'local_path' => null])->workspaceSource())->toBeNull();
});

test('a copy is fetched again only when it is older than the limit', function () {
    $source = sourceRepo('fresh');
    $workspace = Workspace::for(Project::factory()->create());
    $workspace->sync($source);

    commitTo($source, 'ONE.md');
    // Just fetched: not old enough, so the new commit is not picked up.
    expect($workspace->refreshIfStale($source, 300))->toBeFalse()->and($workspace->list())->not->toContain('ONE.md');

    ageWorkspace($workspace);
    expect($workspace->refreshIfStale($source, 300))->toBeTrue()->and($workspace->list())->toContain('ONE.md');
    // It fetched just now, so asking again right away does nothing, and a limit of 0 switches it off.
    commitTo($source, 'TWO.md');
    expect($workspace->refreshIfStale($source, 300))->toBeFalse();
    ageWorkspace($workspace);
    expect($workspace->refreshIfStale($source, 0))->toBeFalse()->and($workspace->list())->not->toContain('TWO.md');
});

test('a copy made from the URL follows the folder only when the project has one registered', function () {
    $url = sourceRepo('from-url');
    $folder = sourceRepo('from-folder');
    foreach ([[$url, 'URL.md'], [$folder, 'FOLDER.md']] as [$repo, $file]) {
        commitTo($repo, $file);
    }
    // Two unrelated histories would not merge, so the folder is a clone of the URL with one more commit, as a working checkout is.
    File::deleteDirectory($folder);
    Process::run(['git', 'clone', '-q', $url, $folder]);
    commitTo($folder, 'LOCAL-ONLY.md');

    $project = Project::factory()->create();
    $workspace = Workspace::for($project);
    $workspace->sync($url);
    expect($workspace->list())->not->toContain('LOCAL-ONLY.md');

    // Syncing with the URL again leaves the copy where it was. Only a registered folder moves it, and that is one step: follow, then fetch.
    $workspace->sync($folder);
    expect($workspace->list())->not->toContain('LOCAL-ONLY.md');

    $workspace->follow($folder);
    $workspace->sync($folder);
    expect($workspace->list())->toContain('LOCAL-ONLY.md');
});

test('refreshing never throws, and a source that cannot be fetched is not retried for a minute', function () {
    $source = sourceRepo('vanishing');
    $project = Project::factory()->create(['local_path' => null, 'repository_url' => $source]);
    $workspace = Workspace::for($project);
    $workspace->sync($source);
    $before = $workspace->snapshot();

    File::deleteDirectory($source);
    ageWorkspace($workspace);
    // The folder is gone, and the project still has its URL, which is the same dead path: the fetch fails and the old copy stays.
    Workspace::refresh($project);
    expect($workspace->snapshot())->toBe($before)->and($workspace->exists())->toBeTrue();

    // The failure is remembered, so the next turn does not try again at once.
    expect(Cache::has('workspace-refresh:'.$project->id.':retry'))->toBeTrue()->and($workspace->refreshIfStale($source, 300))->toBeFalse();
});

test('an agent turn refreshes the copy of the code it will read', function () {
    $source = sourceRepo('turn');
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(['local_path' => null, 'repository_url' => $source]), $owner);
    $workspace = Workspace::for($project);
    $workspace->sync($source);

    $factory = FactoryInstance::factory()->for($project, 'project')->create();
    $factory->createDefaultAgent()->update(['name' => 'Lead', 'provider' => 'ollama', 'model' => 'test']);
    $ops = FactoryOperations::for($factory);

    commitTo($source, 'NEWER.md');
    ageWorkspace($workspace);
    expect($workspace->list())->not->toContain('NEWER.md');

    FactoryAgent::fake(['Read it.']);
    $ops->conversationSend(Actor::human($owner), $ops->conversationStart(Actor::human($owner)), 'Look at the project.');

    expect($workspace->list())->toContain('NEWER.md');
});

test('preparing the workspace from the command follows a registered folder, and keeps the URL otherwise', function () {
    $url = sourceRepo('cmd-url');
    $folder = sourceRepo('cmd-folder');
    File::deleteDirectory($folder);
    Process::run(['git', 'clone', '-q', $url, $folder]);
    commitTo($folder, 'LOCAL-ONLY.md');

    $plain = Project::factory()->create(['repository_url' => $url, 'local_path' => null]);
    $registered = Project::factory()->create(['repository_url' => $url, 'local_path' => $folder]);
    foreach ([$plain, $registered] as $project) {
        $this->artisan('factory:workspace', ['project' => (string) $project->id, '--source' => $url])->assertSuccessful();
        $this->artisan('factory:workspace', ['project' => (string) $project->id])->assertSuccessful();
    }

    expect(Workspace::for($plain)->list())->not->toContain('LOCAL-ONLY.md')
        ->and(Workspace::for($registered)->list())->toContain('LOCAL-ONLY.md');
});
