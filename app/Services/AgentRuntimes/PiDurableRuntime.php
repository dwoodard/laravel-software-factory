<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;

final class PiDurableRuntime implements AgentRuntime
{
    public function name(): string
    {
        return 'pi-durable';
    }

    public function available(): bool
    {
        // A Node service and safe PHP transport must be implemented first.
        return false;
    }
}
