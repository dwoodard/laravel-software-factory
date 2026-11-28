<?php

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\StepRun;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use Laravel\Sanctum\Sanctum;

/** One project with a full chain of children, owned by $owner. */
function chain(User $owner): array
{
    $project = grant(Project::factory()->create(), $owner);
    $factory = FactoryInstance::factory()->for($project, 'project')->create();
    $agent = Agent::factory()->for($factory, 'factoryInstance')->create();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create();
    $run = WorkflowRun::factory()->for($item, 'workItem')->create();
    $step = StepRun::factory()->for($run, 'workflowRun')->create();
    $approval = ApprovalRequest::factory()->for($step, 'stepRun')->create();

    return compact('project', 'factory', 'agent', 'item', 'run', 'step', 'approval');
}

function resourceUrls(array $c): array
{
    return [
        "projects/{$c['project']->id}", "factories/{$c['factory']->id}", "agents/{$c['agent']->id}",
        "work-items/{$c['item']->id}", "workflow-runs/{$c['run']->id}", "step-runs/{$c['step']->id}",
        "approval-requests/{$c['approval']->id}",
    ];
}

test('unauthenticated requests are rejected', function () {
    $this->getJson('/api/v1/projects')->assertUnauthorized();
    $this->postJson('/api/v1/projects/register', ['name' => 'x'])->assertUnauthorized();
});

test('an owner can read and change their own chain', function () {
    $owner = User::factory()->create();
    $c = chain($owner);
    Sanctum::actingAs($owner, ['*']);

    foreach (resourceUrls($c) as $url) {
        $this->getJson("/api/v1/{$url}")->assertOk();
    }

    $this->getJson("/api/v1/projects/{$c['project']->id}/factories")->assertOk()->assertJsonCount(1, 'data');
    $this->patchJson("/api/v1/factories/{$c['factory']->id}", ['mission' => 'm'])->assertOk();
});

test('a non-member cannot see or change anything in another project', function () {
    $c = chain(User::factory()->create());
    Sanctum::actingAs(User::factory()->create(), ['*']);

    foreach (resourceUrls($c) as $url) {
        $this->getJson("/api/v1/{$url}")->assertNotFound();
        $this->patchJson("/api/v1/{$url}", [])->assertNotFound();
        $this->deleteJson("/api/v1/{$url}")->assertNotFound();
    }

    foreach (['projects/%d/factories' => 'project', 'factories/%d/agents' => 'factory', 'factories/%d/work-items' => 'factory', 'work-items/%d/workflow-runs' => 'item', 'workflow-runs/%d/step-runs' => 'run', 'step-runs/%d/approval-requests' => 'step'] as $path => $key) {
        $url = '/api/v1/'.sprintf($path, $c[$key]->id);
        $this->getJson($url)->assertNotFound();
        $this->postJson($url, ['name' => 'x', 'slug' => 'x', 'title' => 'x'])->assertNotFound();
    }

    $this->postJson("/api/v1/work-items/{$c['item']->id}/execute")->assertNotFound();
    $this->putJson("/api/v1/agents/{$c['agent']->id}/tools", ['tools' => []])->assertNotFound();

    expect(FactoryInstance::count())->toBe(1)->and(WorkItem::count())->toBe(1);
});

test('projects are listed only for their members', function () {
    chain(User::factory()->create());
    $me = User::factory()->create();
    $mine = grant(Project::factory()->create(), $me);
    Sanctum::actingAs($me, ['*']);

    $this->getJson('/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
});

test('a plain member can read, create and run but not change or delete', function () {
    $c = chain(User::factory()->create());
    $member = User::factory()->create();
    grant($c['project'], $member, 'member');
    Sanctum::actingAs($member, ['*']);

    $this->getJson("/api/v1/factories/{$c['factory']->id}")->assertOk();
    $this->postJson("/api/v1/projects/{$c['project']->id}/factories", ['name' => 'New', 'slug' => 'new'])->assertCreated();
    $this->patchJson("/api/v1/factories/{$c['factory']->id}", ['mission' => 'x'])->assertForbidden();
    $this->deleteJson("/api/v1/projects/{$c['project']->id}")->assertForbidden();
    $this->putJson("/api/v1/agents/{$c['agent']->id}/tools", ['tools' => []])->assertForbidden();
    $this->postJson("/api/v1/work-items/{$c['item']->id}/execute")->assertStatus(202);
    expect($c['item']->runs()->latest('id')->first()->requested_by_user_id)->toBe($member->id);
});

test('tools are readable by everyone but only admins can change them', function () {
    $tool = ToolDefinition::factory()->create();
    Sanctum::actingAs(User::factory()->create(), ['*']);

    $this->getJson("/api/v1/tools/{$tool->id}")->assertOk();
    $this->postJson('/api/v1/tools', ['name' => 'a', 'version' => '1'])->assertForbidden();
    $this->deleteJson("/api/v1/tools/{$tool->id}")->assertForbidden();
});

test('an admin can reach every project', function () {
    $c = chain(User::factory()->create());
    Sanctum::actingAs(User::factory()->create(['email' => 'admin@admin.com']), ['*']);

    $this->getJson("/api/v1/factories/{$c['factory']->id}")->assertOk();
    $this->getJson('/api/v1/projects')->assertJsonCount(1, 'data');
});

test('registration never returns or exposes another user project', function () {
    $other = User::factory()->create();
    $theirs = grant(Project::factory()->create(['repository_url' => 'git@github.com:a/b.git']), $other);

    Sanctum::actingAs(User::factory()->create(), ['*']);
    $mine = $this->postJson('/api/v1/projects/register', ['name' => 'b', 'repository_url' => 'git@github.com:a/b.git'])->assertCreated()->json('data');
    $this->postJson('/api/v1/projects/register', ['name' => 'b', 'uuid' => $theirs->uuid])->assertCreated();

    expect($mine['uuid'])->not->toBe($theirs->uuid)->and(Project::count())->toBe(3);
});

test('factory:grant adds a member', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create();

    $this->artisan('factory:grant', ['email' => $user->email, 'project' => $project->uuid, '--role' => 'owner'])->assertSuccessful();
    expect($project->roleOf($user))->toBe('owner');
    $this->artisan('factory:grant', ['email' => 'no@example.com', 'project' => $project->uuid])->assertFailed();
});
