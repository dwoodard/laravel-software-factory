<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;

final class LaravelAiRuntime implements AgentRuntime
{
    public function name(): string
    {
        return 'laravel-ai';
    }

    public function available(): bool
    {
        // The SDK is installed, but durable execution is not yet implemented.
        return false;
    }
}
