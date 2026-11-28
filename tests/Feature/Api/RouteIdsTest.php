<?php

use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

test('API ids that are not whole numbers are a 404, never the record their leading digits match', function () {
    $me = User::factory()->create();
    $project = grant(Project::factory()->create(), $me);
    $first = FactoryInstance::factory()->for($project, 'project')->create();
    $second = FactoryInstance::factory()->for($project, 'project')->create();
    Sanctum::actingAs($me, ['*']);

    $this->getJson("/api/v1/factories/{$second->id}")->assertOk()->assertJsonPath('data.id', $second->id);

    // A UUID that starts with the digits of another record's id, and an id with trailing junk.
    $this->getJson("/api/v1/factories/{$first->id}-0000-aaaa-bbbb-cccccccccccc")->assertNotFound();
    $this->getJson("/api/v1/factories/{$second->id}abc")->assertNotFound();
    $this->getJson("/api/v1/factories/{$second->uuid}")->assertNotFound();
    $this->getJson('/api/v1/factories/not-an-id')->assertNotFound();
    $this->getJson('/api/v1/projects/'.$project->id.'x')->assertNotFound();
    $this->postJson("/api/v1/projects/{$project->id}x/workspace")->assertNotFound();
});
