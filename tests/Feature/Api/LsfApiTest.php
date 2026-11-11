<?php

use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Sanctum::actingAs(User::factory()->create()));

test('api requires authentication', function () {
    auth()->forgetGuards();

    $this->getJson('/api/v1/projects')->assertUnauthorized();
});

test('full chain can be created, read, updated and deleted through the api', function () {
    $project = $this->postJson('/api/v1/projects', ['name' => 'Goal', 'slug' => 'goal'])->assertCreated()->json('data');
    $factory = $this->postJson("/api/v1/projects/{$project['id']}/factories", ['name' => 'Billing', 'slug' => 'billing', 'settings' => ['a' => 1]])->assertCreated()->json('data');
    $this->postJson("/api/v1/factories/{$factory['id']}/agents", ['name' => 'Ada', 'runtime' => 'laravel-ai'])->assertCreated();
    $item = $this->postJson("/api/v1/factories/{$factory['id']}/work-items", ['title' => 'Fix test'])->assertCreated()->json('data');
    $run = $this->postJson("/api/v1/work-items/{$item['id']}/workflow-runs", ['definition' => ['steps' => []]])->assertCreated()->json('data');
    $step = $this->postJson("/api/v1/workflow-runs/{$run['id']}/step-runs", ['step_key' => 'one', 'type' => 'code'])->assertCreated()->json('data');
    $approval = $this->postJson("/api/v1/step-runs/{$step['id']}/approval-requests", ['requested_action' => ['action' => 'merge']])->assertCreated()->json('data');

    $this->getJson("/api/v1/projects/{$project['id']}/factories")->assertOk()->assertJsonCount(1, 'data');
    $this->patchJson("/api/v1/factories/{$factory['id']}", ['mission' => 'Own billing'])->assertOk()->assertJsonPath('data.mission', 'Own billing');
    $this->patchJson("/api/v1/approval-requests/{$approval['id']}", ['status' => 'approved'])->assertOk();
    $this->getJson("/api/v1/step-runs/{$step['id']}")->assertOk();

    $this->deleteJson("/api/v1/projects/{$project['id']}")->assertNoContent();
    $this->getJson("/api/v1/factories/{$factory['id']}")->assertNotFound();
});

test('tools can be registered and validation errors are returned', function () {
    Sanctum::actingAs(User::factory()->create(['email' => 'admin@admin.com']));
    $this->postJson('/api/v1/tools', ['name' => 'lint', 'version' => '1.0.0'])->assertCreated()->assertJsonPath('data.approved', false);
    $this->postJson('/api/v1/tools', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'version']);
    $this->postJson('/api/v1/projects', ['name' => 'x', 'slug' => Project::factory()->create()->slug])->assertUnprocessable();
});

test('project registration is idempotent by uuid and by repository url', function () {
    $first = $this->postJson('/api/v1/projects/register', ['name' => 'Goal', 'repository_url' => 'git@github.com:a/goal.git'])
        ->assertCreated()->json('data');

    $this->postJson('/api/v1/projects/register', ['name' => 'Renamed', 'uuid' => $first['uuid']])
        ->assertOk()->assertJsonPath('data.id', $first['id']);

    $this->postJson('/api/v1/projects/register', ['name' => 'Fresh clone', 'repository_url' => 'git@github.com:a/goal.git'])
        ->assertOk()->assertJsonPath('data.uuid', $first['uuid']);

    $other = $this->postJson('/api/v1/projects/register', ['name' => 'Goal'])->assertCreated()->json('data');

    expect($other['slug'])->toBe('goal-2')
        ->and(Project::count())->toBe(2);

    $this->getJson('/api/v1/projects?uuid='.$first['uuid'])->assertOk()->assertJsonCount(1, 'data');
});

test('lsf:token issues a usable token', function () {
    $user = User::factory()->create();

    $this->artisan('lsf:token', ['email' => $user->email])->assertSuccessful();
    $this->artisan('lsf:token', ['email' => 'nobody@example.com'])->assertFailed();

    expect($user->tokens()->count())->toBe(1);
});

test('factories support lifecycle and status', function () {
    $project = grant(Project::factory()->create());

    $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Fix test', 'slug' => 'fix-test', 'lifecycle' => 'temporary'])
        ->assertCreated()->assertJsonPath('data.lifecycle', 'temporary')->assertJsonPath('data.status', 'active');

    $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Bad', 'slug' => 'bad', 'lifecycle' => 'forever'])
        ->assertUnprocessable();
});
