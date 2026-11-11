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
    Sanctum::actingAs($admin);

    $source = sourceRepo('admin-src');
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => $source])->assertOk()->assertJsonStructure(['commit', 'project'])->assertJsonMissingPath('path');
    expect(Workspace::for($project)->exists())->toBeTrue();
});

test('an owner can prepare the workspace only from the registered remote repository', function () {
    Process::fake(['*' => Process::result('abc1234')]);
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(['repository_url' => 'git@example.com:acme/app.git']), $owner);
    Sanctum::actingAs($owner);

    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertOk()->assertJsonPath('commit', 'abc1234');
    Process::assertRan(fn ($p) => in_array('git@example.com:acme/app.git', (array) $p->command, true));

    // Any other source is refused, whether a different remote or a path on this machine.
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => 'git@example.com:someone/else.git'])->assertForbidden();
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => '/Users/someone/private-repo'])->assertForbidden();
});

test('an owner cannot clone a local path even if it was registered as the repository URL', function () {
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(['repository_url' => '/etc']), $owner);
    Sanctum::actingAs($owner);

    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertForbidden();
    expect(Workspace::for($project)->exists())->toBeFalse();
});

test('a project with no repository URL says what to do, and only owners can ask at all', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = grant(Project::factory()->create(['repository_url' => null]), $owner);
    grant($project, $member, 'member');

    Sanctum::actingAs($owner);
    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no repository URL'));

    Sanctum::actingAs($member);
    $this->postJson("/api/v1/projects/{$project->id}/workspace", ['source' => 'https://example.com/a.git'])->assertForbidden();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/v1/projects/{$project->id}/workspace")->assertNotFound();
});
