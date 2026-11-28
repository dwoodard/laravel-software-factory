<?php

use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

function tokenFor(User $user, array $abilities): string
{
    return $user->createToken('t', $abilities)->plainTextToken;
}

test('a read-only token reads but is refused on a write', function () {
    $user = User::factory()->create();
    $project = grant(Project::factory()->create(), $user);
    $token = tokenFor($user, ['read']);

    $this->withToken($token)->getJson('/api/v1/projects')->assertOk();
    $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}", ['name' => 'x'])->assertForbidden();
});

test('a write-only token is refused on a read', function () {
    $user = User::factory()->create();

    $this->withToken(tokenFor($user, ['write']))->getJson('/api/v1/projects')->assertForbidden();
});

test('a legacy token with every ability still works', function () {
    $user = User::factory()->create();

    $this->withToken(tokenFor($user, ['*']))->getJson('/api/v1/projects')->assertOk();
});

test('factory:token issues read and write by default, and only what is asked for', function () {
    $user = User::factory()->create();

    $this->artisan('factory:token', ['email' => $user->email])->assertSuccessful();
    $this->artisan('factory:token', ['email' => $user->email, '--ability' => ['read'], '--name' => 'ro'])->assertSuccessful();

    expect($user->tokens()->where('name', 'factory-cli')->first()->abilities)->toBe(['read', 'write'])
        ->and($user->tokens()->where('name', 'ro')->first()->abilities)->toBe(['read']);

    $this->artisan('factory:token', ['email' => $user->email, '--ability' => ['admin']])->assertFailed();
    $this->artisan('factory:token', ['email' => $user->email, '--ability' => ['*']])->assertFailed();
});

test('a session request is not limited by token abilities', function () {
    Sanctum::actingAs(User::factory()->create(), ['*']);

    $this->getJson('/api/v1/projects')->assertOk();
});
