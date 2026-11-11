<?php

namespace App\Contracts;

interface AgentRuntime
{
    /** Return runtime identity without starting or resuming an agent. */
    public function name(): string;

    /** True only once the adapter is fully implemented and configured. */
    public function available(): bool;
}
