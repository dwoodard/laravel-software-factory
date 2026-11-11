<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Workspaces\Workspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('factory:workspaces:prune {--dry-run : Only list what would be removed}')]
#[Description('Remove workspace folders whose project no longer exists')]
class FactoryWorkspacesPrune extends Command
{
    public function handle(): int
    {
        $known = Project::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $orphans = collect(File::isDirectory(Workspace::base()) ? File::directories(Workspace::base()) : [])
            ->filter(fn (string $dir) => ctype_digit(basename($dir)) && ! in_array(basename($dir), $known, true))
            ->values();

        if ($orphans->isEmpty()) {
            $this->info('No leftover workspaces.');

            return self::SUCCESS;
        }

        foreach ($orphans as $dir) {
            $size = trim((string) shell_exec('du -sh '.escapeshellarg($dir).' 2>/dev/null | cut -f1'));
            $this->line(($this->option('dry-run') ? 'Would remove ' : 'Removing ').basename($dir).($size ? " ({$size})" : ''));
            $this->option('dry-run') || File::deleteDirectory($dir);
        }

        return self::SUCCESS;
    }
}
