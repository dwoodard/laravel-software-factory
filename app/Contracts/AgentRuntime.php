<?php

namespace App\Contracts;

use App\Models\Agent;

interface AgentRuntime
{
    /** Return runtime identity without starting or resuming an agent. */
    public function name(): string;

    /** True only once the adapter is fully implemented and configured. */
    public function available(): bool;

    /** Run one prompt for the agent and return the text answer. Throws when unavailable. */
    public function run(Agent $agent, string $input): string;
}
