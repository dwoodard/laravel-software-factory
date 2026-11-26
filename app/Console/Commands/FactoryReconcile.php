<?php

namespace App\Console\Commands;

use App\Services\Recovery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:reconcile')]
#[Description('Settle runs and conversation turns that a stopped worker left behind')]
class FactoryReconcile extends Command
{
    public function handle(Recovery $recovery): int
    {
        $r = $recovery->run();

        $this->info("Runs: {$r['completed']} completed, {$r['failed']} failed, {$r['requeued']} re-queued, {$r['resumed']} resumed. Turns: {$r['turns_recovered']} recovered, {$r['turns_failed']} failed. Subagents: {$r['subagents_failed']} failed. Tool calls: {$r['tool_calls_failed']} failed.");

        return self::SUCCESS;
    }
}
