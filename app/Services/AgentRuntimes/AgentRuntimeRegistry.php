<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;
use InvalidArgumentException;

final class AgentRuntimeRegistry
{
    /** @var array<string, class-string<AgentRuntime>> */
    private const RUNTIMES = [
        'laravel-ai' => LaravelAiRuntime::class,
        'pi-durable' => PiDurableRuntime::class,
    ];

    public function for(string $name): AgentRuntime
    {
        $class = self::RUNTIMES[$name] ?? throw new InvalidArgumentException("Unknown agent runtime [{$name}].");

        return app($class);
    }
}
