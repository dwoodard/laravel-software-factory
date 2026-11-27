<?php

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Support\Blueprints;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return list<string> the names of the tools $agent has switched on */
function enabledTools(Agent $agent): array
{
    return $agent->tools()->wherePivot('enabled', true)->pluck('name')->unique()->sort()->values()->all();
}

test('every core tool is registered, and none is opt-in, meta-factory or interface', function () {
    expect(array_diff(ToolRegistry::CORE, array_keys(ToolRegistry::all())))->toBe([])
        ->and(array_intersect(ToolRegistry::CORE, [...ToolRegistry::OPT_IN, ...ToolRegistry::META, ...ToolRegistry::INTERFACE]))->toBe([])
        ->and(ToolRegistry::optional())->toEqualCanonicalizing(array_values(array_diff(array_keys(ToolRegistry::all()), ToolRegistry::CORE)));
});

test('with the defaults set to everything, a new lead gets the core and no tool outside it', function () {
    config(['factory.default_tools' => ['*']]);
    $factory = FactoryInstance::factory()->create();

    $tools = enabledTools($factory->createDefaultAgent());

    expect($tools)->toEqualCanonicalizing(ToolRegistry::CORE)
        ->and(array_intersect($tools, ToolRegistry::optional()))->toBe([]);
});

test('a new member gets no tool outside the core, nor the lead and team tools', function () {
    config(['factory.default_tools' => ['*']]);
    $owner = User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent();

    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Helper']);
    $tools = enabledTools($member);

    expect(array_intersect($tools, ToolRegistry::optional()))->toBe([])
        ->and(array_intersect($tools, [...ToolRegistry::TEAM, ...ToolRegistry::LEAD]))->toBe([])
        ->and($tools)->toContain('read_page');
});

test('a tool outside the core reaches a lead only through a blueprint that names it', function () {
    $owner = User::factory()->create();
    $project = grant(Project::factory()->create(), $owner);
    $meta = FactoryInstance::factory()->for($project, 'project')->create();
    $meta->createDefaultAgent();
    FactoryOperations::for($meta)->templateApply(Actor::human($owner), 'meta');
    $dev = FactoryInstance::factory()->for($project, 'project')->create();
    $dev->createDefaultAgent();
    FactoryOperations::for($dev)->templateApply(Actor::human($owner), 'dev-team');

    expect(Blueprints::find('meta')->body['lead_tools'])->toContain('focus_ui')
        ->and(enabledTools($meta->refresh()->lead()))->toContain('focus_ui')
        ->and(enabledTools($dev->refresh()->lead()))->not->toContain('focus_ui');
});

test('the harness view shows the same starting tools a new lead gets', function () {
    config(['factory.default_tools' => ['*']]);
    $groups = MetaFactory::harnesses(['members' => []]);
    $on = array_merge(...array_map(fn (array $g): array => $g['on'], $groups));

    expect($on)->toEqualCanonicalizing(ToolRegistry::CORE);
});
