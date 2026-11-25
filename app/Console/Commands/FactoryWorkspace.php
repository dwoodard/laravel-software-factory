<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Operations\OperationException;
use App\Workspaces\Workspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:workspace {project : Project id or slug} {--source= : Repository URL or path to clone from. Defaults to the project repository URL}')]
#[Description("Create or refresh a project's read-only workspace checkout, which factory tools read from")]
class FactoryWorkspace extends Command
{
    public function handle(): int
    {
        $key = (string) $this->argument('project');
        $project = Project::query()->where('slug', $key)->orWhere('id', ctype_digit($key) ? (int) $key : 0)->first();

        if (! $project) {
            $this->error("No project [{$key}].");

            return self::FAILURE;
        }

        try {
            $workspace = Workspace::for($project);
            ! $this->option('source') && $project->followsFolder() && $workspace->follow((string) $project->local_path);
            $commit = $workspace->sync($this->option('source') ?: $project->workspaceSource());
        } catch (OperationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Workspace for {$project->name} is at {$commit}.");

        return self::SUCCESS;
    }
}
