<?php

namespace App\Console\Commands;

use App\Tools\ToolRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('lsf:tools:sync')]
#[Description('Record the tools this platform ships in the tool registry table')]
class LsfToolsSync extends Command
{
    public function handle(): int
    {
        ToolRegistry::sync();
        $this->info('Registered: '.implode(', ', array_keys(ToolRegistry::all())));

        return self::SUCCESS;
    }
}
