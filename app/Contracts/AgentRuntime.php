<?php

namespace App\Contracts;

use App\Models\Agent;
use App\Models\StepRun;
use App\Models\User;

interface AgentRuntime
{
    /** Return runtime identity without starting or resuming an agent. */
    public function name(): string;

    /** True only once the adapter is fully implemented and configured. */
    public function available(): bool;

    /** Run one prompt for the agent and return the text answer. Throws when unavailable. The step, when given, is what its tool calls are recorded against. */
    public function run(Agent $agent, string $input, ?StepRun $step = null): string;

    /**
     * Continue a stored conversation with one message and return the reply text. The SDK stores the messages.
     *
     * @param  list<string>  $images  paths of attached pictures on the private disk
     */
    public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string;
}
