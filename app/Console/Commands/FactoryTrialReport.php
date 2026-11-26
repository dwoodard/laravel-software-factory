<?php

namespace App\Console\Commands;

use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\TrialReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

#[Signature('factory:trial-report {factory : The factory id or uuid} {--from= : The first day, such as 2026-11-26} {--to= : The last day, inclusive (default: today)}')]
#[Description('Print the trial\'s metrics for a factory as a Markdown table, and keep them as a page in the factory')]
class FactoryTrialReport extends Command
{
    public function handle(TrialReport $report): int
    {
        $id = (string) $this->argument('factory');
        $factory = FactoryInstance::query()->where(ctype_digit($id) ? 'id' : 'uuid', $id)->first();
        if (! $factory) {
            $this->error('No such factory.');

            return self::FAILURE;
        }

        $to = Carbon::parse((string) ($this->option('to') ?: 'today'))->endOfDay();
        $from = Carbon::parse((string) ($this->option('from') ?: $to->copy()->subDays(13)->toDateString()))->startOfDay();
        $title = "Trial report {$from->toDateString()} to {$to->toDateString()}";
        $markdown = rtrim(TrialReport::markdown($report->metrics($factory, $from, $to), $title)."\n".TrialReport::specFeedback($factory, $from, $to))."\n";
        $this->line($markdown);

        // Kept as a page, so it is visible in the client. A report for the same period is replaced, not duplicated.
        $ops = FactoryOperations::for($factory);
        $html = Str::markdown($markdown);
        $page = $factory->pages()->where('title', $title)->where('kind', 'page')->first();
        $page ? $ops->pageUpdate(Actor::system(), $page, ['html' => $html]) : $ops->pageCreate(Actor::system(), ['title' => $title, 'html' => $html]);
        $this->info("Saved as the page \"{$title}\".");

        return self::SUCCESS;
    }
}
