<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;
use InvalidArgumentException;

final class AgentRuntimeRegistry
{
    /** @var array<string, class-string<AgentRuntime>> */
    private const RUNTIMES = [
        'laravel-ai' => LaravelAiRuntime::class,
        'codex-cli' => CodexCliRuntime::class,
        'claude-cli' => ClaudeCliRuntime::class,
        'pi-durable' => PiDurableRuntime::class,
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::RUNTIMES);
    }

    public function for(string $name): AgentRuntime
    {
        $class = self::RUNTIMES[$name] ?? throw new InvalidArgumentException("Unknown agent runtime [{$name}].");

        return app($class);
    }
}
