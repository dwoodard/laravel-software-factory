<?php

namespace App\Console\Commands;

use App\Services\Notifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:notify')]
#[Description('Send the notifications that are due: what waits for each person, at most once every 15 minutes, outside quiet hours')]
class FactoryNotify extends Command
{
    public function handle(Notifier $notifier): int
    {
        $this->info("Notified {$notifier->flush()} person(s).");

        return self::SUCCESS;
    }
}
