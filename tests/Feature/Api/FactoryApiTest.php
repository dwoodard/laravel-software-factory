<?php

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Sanctum::actingAs(User::factory()->create(), ['*']));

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

test('an approval request is created pending and decided only as approved or denied, once', function () {
    $project = $this->postJson('/api/v1/projects', ['name' => 'Gate', 'slug' => 'gate'])->assertCreated()->json('data');
    $factory = $this->postJson("/api/v1/projects/{$project['id']}/factories", ['name' => 'Ops', 'slug' => 'ops'])->assertCreated()->json('data');
    $item = $this->postJson("/api/v1/factories/{$factory['id']}/work-items", ['title' => 'Ship'])->assertCreated()->json('data');
    $run = $this->postJson("/api/v1/work-items/{$item['id']}/workflow-runs", ['definition' => ['steps' => []]])->assertCreated()->json('data');
    $step = $this->postJson("/api/v1/workflow-runs/{$run['id']}/step-runs", ['step_key' => 'one', 'type' => 'code'])->assertCreated()->json('data');
    $url = "/api/v1/step-runs/{$step['id']}/approval-requests";

    $this->postJson($url, ['requested_action' => ['action' => 'merge'], 'status' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $approval = $this->postJson($url, ['requested_action' => ['action' => 'merge']])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');

    $this->patchJson("/api/v1/approval-requests/{$approval['id']}", ['status' => 'rejected'])->assertUnprocessable();
    $this->patchJson("/api/v1/approval-requests/{$approval['id']}", ['status' => 'pending'])->assertUnprocessable();
    $this->patchJson("/api/v1/approval-requests/{$approval['id']}", ['status' => 'denied'])->assertOk()->assertJsonPath('data.status', 'denied');
    $this->patchJson("/api/v1/approval-requests/{$approval['id']}", ['status' => 'approved'])->assertUnprocessable();

    expect(ApprovalRequest::find($approval['id']))->status->toBe('denied')->decided_by_user_id->toBe(auth()->id());
});

test('tools can be registered and validation errors are returned', function () {
    Sanctum::actingAs(User::factory()->create(['email' => 'admin@admin.com']), ['*']);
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

test('factory:token issues a usable token', function () {
    $user = User::factory()->create();

    $this->artisan('factory:token', ['email' => $user->email])->assertSuccessful();
    $this->artisan('factory:token', ['email' => 'nobody@example.com'])->assertFailed();

    expect($user->tokens()->count())->toBe(1);
});

test('factories support lifecycle and status', function () {
    $project = grant(Project::factory()->create());

    $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Fix test', 'slug' => 'fix-test', 'lifecycle' => 'temporary'])
        ->assertCreated()->assertJsonPath('data.lifecycle', 'temporary')->assertJsonPath('data.status', 'active');

    $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Bad', 'slug' => 'bad', 'lifecycle' => 'forever'])
        ->assertUnprocessable();
});

test('a factory slug already used in the project is refused with a message, not a server error', function () {
    $project = grant(Project::factory()->create());
    $other = grant(Project::factory()->create());
    $first = $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Inspector', 'slug' => 'inspector'])->assertCreated()->json('data');

    $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Inspector', 'slug' => 'inspector'])
        ->assertUnprocessable()->assertJsonPath('errors.slug.0', 'This project already has a factory called "inspector". Use it with: factory use inspector');

    // The same slug is free in another project, and a factory keeps its own slug when it is updated.
    $this->postJson("/api/v1/projects/{$other->id}/factories", ['name' => 'Inspector', 'slug' => 'inspector'])->assertCreated();
    $this->patchJson("/api/v1/factories/{$first['id']}", ['slug' => 'inspector', 'mission' => 'Read'])->assertOk();

    $second = $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Billing', 'slug' => 'billing'])->assertCreated()->json('data');
    $this->patchJson("/api/v1/factories/{$second['id']}", ['slug' => 'inspector'])->assertUnprocessable()->assertJsonValidationErrors(['slug']);
});

test('runs and results can be read for the CLI', function () {
    Queue::fake();
    $me = auth()->user();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $me), 'project')->create();
    Agent::factory()->for($factory, 'factoryInstance')->create(['provider' => 'ollama', 'model' => 'gemma3:4b']);
    $item = $this->postJson("/api/v1/factories/{$factory->id}/work-items", ['title' => 'Review billing'])->assertCreated()->json('data');
    $started = $this->postJson("/api/v1/work-items/{$item['id']}/execute")->assertStatus(202)->json('data');

    expect($started['work_item_title'])->toBe('Review billing')->and($started['agent_info']['model'])->toBe('gemma3:4b');

    $this->getJson("/api/v1/factories/{$factory->id}/runs")->assertOk()->assertJsonPath('data.0.id', $started['id'])->assertJsonPath('data.0.work_item_title', 'Review billing');
    $this->getJson("/api/v1/workflow-runs/{$started['id']}/result")->assertOk()
        ->assertJsonPath('factory.uuid', $factory->uuid)->assertJsonPath('steps.0.step_key', 'ai')->assertJsonPath('history.0.kind', 'work-item.created')->assertJsonPath('history.1.kind', 'run.started');

    Sanctum::actingAs(User::factory()->create(), ['*']);
    $this->getJson("/api/v1/factories/{$factory->id}/runs")->assertNotFound();
    $this->getJson("/api/v1/workflow-runs/{$started['id']}/result")->assertNotFound();
});
