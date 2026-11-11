<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature/Api');

/** Give a user (default: the signed-in one) a role on a project. */
function grant(Project $project, ?User $user = null, string $role = 'owner'): Project
{
    $project->members()->syncWithoutDetaching([($user ?? auth()->user())->id => ['role' => $role]]);

    return $project;
}
