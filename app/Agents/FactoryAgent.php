<?php

namespace App\Agents;

use App\Models\Agent as AgentRecord;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Promptable;

/**
 * The SDK agent behind a factory conversation. It is built from the stored agent record
 * (instructions, provider, model) and remembers its messages through the SDK's conversation store.
 */
class FactoryAgent implements Agent, Conversational
{
    use Promptable, RemembersConversations;

    public function __construct(private readonly AgentRecord $record) {}

    public function instructions(): string
    {
        return (string) $this->record->instructions;
    }
}
