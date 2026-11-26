<?php

namespace App\Console\Commands;

use App\Models\FactoryInstance;
use App\Services\SpeedReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('factory:speed {factory : The factory id or uuid} {--days=14 : How many days back to look, ending today}')]
#[Description('Show where the time went for each accepted work item: waiting on a person at each gate, or not. Read only.')]
class FactorySpeed extends Command
{
    public function handle(SpeedReport $report): int
    {
        $id = (string) $this->argument('factory');
        $factory = FactoryInstance::query()->where(ctype_digit($id) ? 'id' : 'uuid', $id)->first();
        if (! $factory) {
            $this->error('No such factory.');

            return self::FAILURE;
        }

        $days = (int) $this->option('days');
        if ($days < 1) {
            $this->error('--days must be 1 or more.');

            return self::FAILURE;
        }

        $to = Carbon::now()->endOfDay();
        $from = $to->copy()->subDays($days - 1)->startOfDay();
        $this->line("Speed for {$factory->name}, {$from->toDateString()} to {$to->toDateString()}\n");
        $this->line(SpeedReport::markdown($report->measure($factory, $from, $to)));

        return self::SUCCESS;
    }
}
