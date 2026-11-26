<?php

use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: User, 1: FactoryInstance} an owner and a factory started from the Dev team template */
function devTeam(): array
{
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent();
    FactoryOperations::for($factory)->templateApply(Actor::human($owner), 'dev-team');

    return [$owner, $factory];
}

test('the Dev team template gives each agent its pipeline duty', function () {
    [, $factory] = devTeam();

    expect($factory->agents()->pluck('duty', 'name')->all())->toEqual(['Lead' => 'planner', 'Developer' => 'developer', 'Tester' => 'tester', 'Reviewer' => 'reviewer']);

    $team = FactoryOperations::for($factory)->pipelineTeam();
    expect($team['developer']->name)->toBe('Developer')->and($team['planner']->name)->toBe('Lead')
        ->and($team['tester']->name)->toBe('Tester')->and($team['reviewer']->name)->toBe('Reviewer');
});

test('a pipeline needs exactly one developer and at most one reviewer, and planner and tester are optional', function () {
    [$owner, $factory] = devTeam();
    $ops = FactoryOperations::for($factory);
    $agent = fn (string $name) => $factory->agents()->where('name', $name)->first();

    $ops->agentDutySet(Actor::human($owner), $agent('Tester'), 'none');
    $ops->agentDutySet(Actor::human($owner), $agent('Lead'), 'none');
    expect($ops->pipelineTeam())->planner->toBeNull()->tester->toBeNull();

    $ops->agentDutySet(Actor::human($owner), $agent('Tester'), 'reviewer');
    expect(fn () => $ops->pipelineTeam())->toThrow(OperationException::class, '2 agents with the reviewer duty');

    $ops->agentDutySet(Actor::human($owner), $agent('Tester'), 'none');
    $ops->agentDutySet(Actor::human($owner), $agent('Developer'), 'none');
    expect(fn () => $ops->pipelineTeam())->toThrow(OperationException::class, 'no developer');
});

test('only a person sets a duty, to a known one, in Settings or the operation', function () {
    [$owner, $factory] = devTeam();
    $ops = FactoryOperations::for($factory);
    $tester = $factory->agents()->where('name', 'Tester')->first();

    expect(fn () => $ops->agentDutySet(Actor::agent($factory->lead()), $tester, 'developer'))->toThrow(OperationException::class, 'Only a person')
        ->and(fn () => $ops->agentDutySet(Actor::human($owner), $tester, 'boss'))->toThrow(OperationException::class, 'one of');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent?m={$tester->handle}", ['duty' => 'none'])->assertSessionHasNoErrors();
    expect($tester->refresh()->duty)->toBe('none')
        ->and($factory->events()->where('kind', 'agent.duty')->where('subject', "agent:{$tester->id}")->count())->toBe(2);

    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $this->actingAs($member)->patch("/factories/{$factory->uuid}/agent?m={$tester->handle}", ['duty' => 'tester'])->assertForbidden();
});
