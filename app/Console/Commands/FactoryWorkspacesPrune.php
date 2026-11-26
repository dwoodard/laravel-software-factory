<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\WorkflowRun;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('factory:workspaces:prune {--dry-run : Only list what would be removed}')]
#[Description('Remove workspace folders whose project no longer exists, and run copies of runs that finished more than 14 days ago')]
class FactoryWorkspacesPrune extends Command
{
    public function handle(): int
    {
        $known = Project::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $orphans = collect(File::isDirectory(Workspace::base()) ? File::directories(Workspace::base()) : [])
            ->filter(fn (string $dir) => ctype_digit(basename($dir)) && ! in_array(basename($dir), $known, true))
            ->values();

        // A run's copy is kept for 14 days after the run finished, so its change can still be looked at, and for as long as its
        // change set waits for review. One whose run is gone goes too. Only folders named by a run id inside a factory's folder
        // of run copies are considered.
        $runsBase = WorkingCopy::base().'/runs';
        $keep = WorkflowRun::query()
            ->where(fn ($q) => $q->whereNull('finished_at')->orWhere('finished_at', '>', now()->subDays(14))
                ->orWhereHas('changeSet', fn ($set) => $set->where('status', 'pending_review')))
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $runs = collect(File::isDirectory($runsBase) ? File::directories($runsBase) : [])
            ->filter(fn (string $dir) => ctype_digit(basename($dir)))
            ->flatMap(fn (string $dir) => File::directories($dir))
            ->filter(fn (string $dir) => ctype_digit(basename($dir)) && ! in_array(basename($dir), $keep, true))
            ->values();
        $orphans = $orphans->merge($runs);

        if ($orphans->isEmpty()) {
            $this->info('No leftover workspaces. No old run copies.');

            return self::SUCCESS;
        }

        foreach ($orphans as $dir) {
            $size = trim((string) shell_exec('du -sh '.escapeshellarg($dir).' 2>/dev/null | cut -f1'));
            $label = str_starts_with($dir, $runsBase.'/') ? 'run copy '.substr($dir, strlen($runsBase) + 1) : basename($dir);
            $this->line(($this->option('dry-run') ? 'Would remove ' : 'Removing ').$label.($size ? " ({$size})" : ''));
            $this->option('dry-run') || File::deleteDirectory($dir);
        }

        return self::SUCCESS;
    }
}
