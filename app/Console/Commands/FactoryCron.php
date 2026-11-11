<?php

namespace App\Console\Commands;

use App\Services\CronRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:cron')]
#[Description('Fire the factories\' scheduled prompts that are due this minute')]
class FactoryCron extends Command
{
    public function handle(CronRunner $runner): int
    {
        $this->info("Fired {$runner->fireDue()} scheduled job(s).");

        return self::SUCCESS;
    }
}
