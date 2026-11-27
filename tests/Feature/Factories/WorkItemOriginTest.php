<?php

use App\Models\Agent;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('a work item says which agent made it and the team conversation it came out of', function () {
    $owner = User::factory()->create();
    $factory = teamFactory($owner);
    $planner = Agent::factory()->create(['factory_id' => $factory->id, 'name' => 'Planner', 'handle' => 'planner']);
    $conversation = $factory->conversations()->create(['agent_id' => $planner->id, 'title' => 'C-2 Resume Ruckus plan, Phase 1']);
    $room = DB::table('factory_rooms')->insertGetId(['factory_id' => $factory->id, 'number' => 2, 'title' => 'Resume Ruckus plan, Phase 1', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('factory_room_members')->insert(['room_id' => $room, 'agent_id' => $planner->id, 'conversation_id' => $conversation->id, 'created_at' => now(), 'updated_at' => now()]);

    $ops = FactoryOperations::for($factory);
    $id = $ops->workItemCreate(Actor::agent($planner), ['title' => 'P1-1 Roku app skeleton', 'conversation_id' => $conversation->id])->id;

    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedItem.origin.by', 'Planner')
        ->where('selectedItem.origin.room', ['ref' => 'C-2', 'title' => 'Resume Ruckus plan, Phase 1'])
        ->where('selectedItem.origin.conversation_title', null));

    // From a one-to-one conversation it names that conversation; made by a person it names the person.
    $alone = $factory->conversations()->create(['agent_id' => $planner->id, 'title' => 'Sketching the plan']);
    $other = $ops->workItemCreate(Actor::agent($planner), ['title' => 'P1-2 health endpoint', 'conversation_id' => $alone->id])->id;
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$other}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedItem.origin.room', null)->where('selectedItem.origin.conversation_title', 'Sketching the plan'));

    $mine = $ops->workItemCreate(Actor::human($owner), ['title' => 'By hand'])->id;
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$mine}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('selectedItem.origin.by', $owner->name)->where('selectedItem.origin.room', null));
});
