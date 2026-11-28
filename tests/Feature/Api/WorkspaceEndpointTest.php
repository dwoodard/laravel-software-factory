<?php

use App\Models\Project;
use App\Models\User;
use App\Workspaces\Workspace;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['factory.workspaces_path' => sys_get_temp_dir().'/factory-ws-'.uniqid(), 'factory.admin_emails' => ['boss@example.com']]);
});

afterEach(function () {
    File::deleteDirectory((string) config('factory.workspaces_path'));
});

test('an administrator can prepare a workspace from a local checkout', function () {
    $admin = User::factory()->create(['email' => 'boss@example.com']);
    $project = Project::factory()->create();
    Sanctum::actingAs($admin, ['*']);

    $source = sourceRepo('admin-src');
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => $source])->assertOk()->assertJsonStructure(['commit', 'project'])->assertJsonMissingPath('path');
    expect(Workspace::for($project)->exists())->toBeTrue();
});

test('an owner can prepare the workspace only from the registered remote repository', function () {
    Process::fake(['*' => Process::result('abc1234')]);
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(['repository_url' => 'git@example.com:acme/app.git']), $owner);
    Sanctum::actingAs($owner, ['*']);

    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertOk()->assertJsonPath('commit', 'abc1234');
    Process::assertRan(fn ($p) => in_array('git@example.com:acme/app.git', (array) $p->command, true));

    // Any other source is refused, whether a different remote or a path on this machine.
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => 'git@example.com:someone/else.git'])->assertForbidden();
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => '/Users/someone/private-repo'])->assertForbidden();
});

test('an owner cannot clone a local path even if it was registered as the repository URL', function () {
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(['repository_url' => '/etc']), $owner);
    Sanctum::actingAs($owner, ['*']);

    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertForbidden();
    expect(Workspace::for($project)->exists())->toBeFalse();
});

test('a project with no repository URL says what to do, and only owners can ask at all', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = grant(Project::factory()->create(['repository_url' => null]), $owner);
    grant($project, $member, 'member');

    Sanctum::actingAs($owner, ['*']);
    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no repository URL'));

    Sanctum::actingAs($member, ['*']);
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => 'https://example.com/a.git'])->assertForbidden();

    Sanctum::actingAs(User::factory()->create(), ['*']);
    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertNotFound();
});

test('an owner can remove the copy of the code and the project stays, and a member or stranger cannot', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);
    grant($project, $member, 'member');
    Workspace::for($project)->sync(sourceRepo('removable'));
    expect(Workspace::for($project)->exists())->toBeTrue();

    Sanctum::actingAs($member, ['*']);
    $this->deleteJson("/api/v1/projects/{$project->id}/workspace")->assertForbidden();
    Sanctum::actingAs(User::factory()->create(), ['*']);
    $this->deleteJson("/api/v1/projects/{$project->id}/workspace")->assertNotFound();
    expect(Workspace::for($project)->exists())->toBeTrue();

    Sanctum::actingAs($owner, ['*']);
    $this->deleteJson("/api/v1/projects/{$project->id}/workspace")->assertOk()->assertJsonPath('deleted', true);
    expect(Workspace::for($project)->exists())->toBeFalse()->and(Project::find($project->id))->not->toBeNull();

    // Nothing there any more is not an error.
    $this->deleteJson("/api/v1/projects/{$project->id}/workspace")->assertOk()->assertJsonPath('deleted', false);
});

test('deleting a project removes its workspace, so a later project with the same id cannot read it', function () {
    $project = Project::factory()->create();
    Workspace::for($project)->sync(sourceRepo('gone-with-project'));
    $folder = Workspace::for($project)->root;
    expect(is_dir($folder))->toBeTrue();

    $project->delete();

    expect(is_dir($folder))->toBeFalse();
});

test('removing a workspace never follows a link out of it and refuses anything but a project id folder', function () {
    $project = Project::factory()->create();
    Workspace::for($project)->sync(sourceRepo('with-link'));   // the source repo contains a link to a file outside it
    $outside = sys_get_temp_dir().'/factory-outside-'.uniqid();
    mkdir($outside);
    file_put_contents("{$outside}/keep.txt", 'keep');
    symlink($outside, Workspace::for($project)->root.'/link-to-outside');

    expect(Workspace::for($project)->destroy())->toBeTrue()->and(file_get_contents("{$outside}/keep.txt"))->toBe('keep');

    $notAnId = new ReflectionClass(Workspace::class);
    $made = $notAnId->newInstanceWithoutConstructor();
    (new ReflectionProperty(Workspace::class, 'root'))->setValue($made, Workspace::base().'/not-an-id');
    mkdir(Workspace::base().'/not-an-id', 0777, true);
    expect($made->destroy())->toBeFalse()->and(is_dir(Workspace::base().'/not-an-id'))->toBeTrue();
    File::deleteDirectory($outside);
});

test('pruning removes workspace folders with no project and keeps the rest', function () {
    $kept = Project::factory()->create();
    Workspace::for($kept)->sync(sourceRepo('kept'));
    $leftover = Workspace::base().'/'.($kept->id + 50);
    mkdir($leftover, 0777, true);
    file_put_contents("{$leftover}/old.txt", 'old');

    $this->artisan('factory:workspaces:prune --dry-run')->expectsOutputToContain('Would remove '.($kept->id + 50))->assertSuccessful();
    expect(is_dir($leftover))->toBeTrue();

    $this->artisan('factory:workspaces:prune')->assertSuccessful();
    expect(is_dir($leftover))->toBeFalse()->and(Workspace::for($kept)->exists())->toBeTrue();

    $this->artisan('factory:workspaces:prune')->expectsOutputToContain('No leftover workspaces.')->assertSuccessful();
});
