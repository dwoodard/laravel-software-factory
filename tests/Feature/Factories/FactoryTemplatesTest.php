<?php

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Support\Blueprints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function toolsOn(Agent $agent): array
{
    return $agent->tools()->wherePivot('enabled', true)->pluck('name')->all();
}

test('the factory list offers the dev team to start from', function () {
    $owner = User::factory()->create();
    grant(Project::factory()->create(), $owner);

    $this->actingAs($owner)->get('/factories')->assertInertia(fn (Assert $page) => $page
        ->where('templates.0.key', 'dev-team')->where('templates.0.name', 'Dev team')->has('templates.0.description')
        // Each option names its team, so a person picks by who is on it.
        ->where('templates.0.team', ['Lead', 'Developer', 'Tester', 'Reviewer']));
});

test('a factory started from the dev team has its team, coding tools and catch-up job at once, with no approvals', function () {
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);

    $this->actingAs($owner)->post("/projects/{$project->id}/factories", ['name' => 'dev', 'template' => 'dev-team'])->assertSessionHasNoErrors()->assertRedirect();

    $factory = FactoryInstance::query()->where('name', 'dev')->firstOrFail();
    $team = $factory->agents()->orderBy('id')->get()->keyBy('name');
    expect($team->keys()->all())->toBe(['Lead', 'Developer', 'Tester', 'Reviewer'])
        ->and($team['Lead']->role)->toBe(Agent::LEAD)
        ->and($factory->settings['template'])->toBe('dev-team')
        ->and($factory->mission)->toContain('Develop this project')
        ->and($team['Developer']->lane)->not->toBeEmpty()->and($team['Developer']->instructions)->toContain('How you work:');

    // Every agent of the team runs on Claude, on Sonnet, and keeps no provider of the old runtime.
    foreach ($team as $agent) {
        expect([$agent->runtime, $agent->model, $agent->provider])->toBe(['claude-cli', 'sonnet', null], $agent->name);
    }

    $coding = ['write_file', 'edit_file', 'bash', 'list_checks', 'run_check'];
    expect(array_intersect($coding, toolsOn($team['Developer'])))->toEqualCanonicalizing($coding)
        ->and(array_intersect($coding, toolsOn($team['Tester'])))->toEqualCanonicalizing($coding)
        ->and(array_intersect($coding, toolsOn($team['Reviewer'])))->toBe([])
        ->and(array_intersect($coding, toolsOn($team['Lead'])))->toBe([])
        ->and(toolsOn($team['Developer']))->toContain('ask_person')->not->toContain('interrupt_member');

    // The person chose the template, so nothing waits for an approval.
    expect($factory->events()->where('kind', 'approval.requested')->count())->toBe(0)
        ->and($factory->events()->where('kind', 'factory.template')->count())->toBe(1);
    // The first member gave the lead its catch-up job.
    expect($factory->cronJobs()->where('name', 'Team catch-up')->count())->toBe(1);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('factory.template', 'dev-team')->has('team', 4));
});

test('a factory without a template is still a lead alone, and a mission of the persons own wins', function () {
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);

    $this->actingAs($owner)->post("/projects/{$project->id}/factories", ['name' => 'solo'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post("/projects/{$project->id}/factories", ['name' => 'mine', 'template' => 'dev-team', 'mission' => 'Fix issue 12.'])->assertSessionHasNoErrors();

    expect(FactoryInstance::query()->where('name', 'solo')->first()->agents()->count())->toBe(1)
        ->and(FactoryInstance::query()->where('name', 'mine')->first()->mission)->toBe('Fix issue 12.');
});

test('an unknown template is refused, and an agent cannot start a factory from one', function () {
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);

    $this->actingAs($owner)->post("/projects/{$project->id}/factories", ['name' => 'x', 'template' => 'nope'])->assertSessionHasErrors('template');
    expect(FactoryInstance::query()->count())->toBe(0);

    $factory = FactoryInstance::factory()->for($project, 'project')->create();
    $lead = $factory->createDefaultAgent();
    expect(fn () => FactoryOperations::for($factory)->templateApply(Actor::agent($lead), 'dev-team'))->toThrow(OperationException::class, 'Only a person');
    expect($factory->agents()->count())->toBe(1);
});

test('a factory that already has a team cannot take a template', function () {
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent();
    $ops = FactoryOperations::for($factory);
    $ops->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);

    expect(fn () => $ops->templateApply(Actor::human($owner), 'dev-team'))->toThrow(OperationException::class, 'already has a team');
});

test('a lead keeps the reading tools its blueprint names, and steps back from the rest when its first member joins', function () {
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);
    $named = Blueprints::active('dev-team');
    $named->update(['body' => ['lead_tools' => ['list_worktrees', 'read_file', 'list_files', 'search_files']] + $named->body]);

    $this->actingAs($owner)->post("/projects/{$project->id}/factories", ['name' => 'reads', 'template' => 'dev-team'])->assertSessionHasNoErrors();
    $lead = FactoryInstance::query()->where('name', 'reads')->firstOrFail()->lead();
    expect(toolsOn($lead))->toContain('read_file', 'list_files', 'search_files', 'list_worktrees')
        // What the blueprint did not name still goes when the team gets members.
        ->not->toContain('delegate_task', 'get_subagent_run');

    $named->update(['body' => array_diff_key($named->body, ['lead_tools' => 1])]);
    $this->actingAs($owner)->post("/projects/{$project->id}/factories", ['name' => 'plain', 'template' => 'dev-team'])->assertSessionHasNoErrors();
    expect(toolsOn(FactoryInstance::query()->where('name', 'plain')->firstOrFail()->lead()))->not->toContain('read_file', 'list_files', 'search_files');
});
