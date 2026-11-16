<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\StepRun;
use App\Models\User;
use RuntimeException;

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

    public function run(Agent $agent, string $input, ?StepRun $step = null): string
    {
        throw new RuntimeException('The pi-durable runtime is not implemented.');
    }

    public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
    {
        throw new RuntimeException('The pi-durable runtime is not implemented.');
    }
}
