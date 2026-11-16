<?php

namespace App\Tools;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\StepRun;
use App\Models\SubagentRun;
use App\Models\User;

/**
 * Who and where a tool call runs for. It is built by the platform from the agent record, never from
 * model output, so a tool can only reach the factory (and through it, the project) its agent belongs to.
 */
final readonly class ToolContext
{
    public function __construct(
        public FactoryInstance $factory,
        public Agent $agent,
        public ?Conversation $conversation = null,
        public ?User $user = null,
        public ?SubagentRun $subagentRun = null,
        public ?StepRun $stepRun = null,
    ) {}
}
