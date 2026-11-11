<?php

namespace App\Console\Commands;

use App\Tools\ToolRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:tools:sync')]
#[Description('Record the tools this platform ships in the tool registry table')]
class FactoryToolsSync extends Command
{
    public function handle(): int
    {
        ToolRegistry::sync();
        $this->info('Registered: '.implode(', ', array_keys(ToolRegistry::all())));

        return self::SUCCESS;
    }
}
