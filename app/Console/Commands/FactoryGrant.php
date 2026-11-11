<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:grant {email : The user to add} {project : The project uuid} {--role=member : owner or member}')]
#[Description('Give a user access to a project')]
class FactoryGrant extends Command
{
    public function handle(): int
    {
        $role = (string) $this->option('role');
        $user = User::query()->where('email', $this->argument('email'))->first();
        $project = Project::query()->where('uuid', $this->argument('project'))->first();

        if (! $user || ! $project || ! in_array($role, ['owner', 'member'], true)) {
            $this->error('Unknown user or project, or role is not owner or member.');

            return self::FAILURE;
        }

        $project->members()->syncWithoutDetaching([$user->id => ['role' => $role]]);
        $this->info("{$user->email} is now {$role} of {$project->name}.");

        return self::SUCCESS;
    }
}
