<?php

namespace App\Jobs;

use App\Models\Decision;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A person often answers a question while the agent that asked is still finishing the answer it asked in. That
 * conversation takes no message then, so this waits for the answer to end and gives the agent the person's reply.
 */
class TellDecisionAsker implements ShouldQueue
{
    use Queueable;

    /** About ten minutes of waiting, which is longer than most answers. After that the person can tell the agent. */
    public int $tries = 40;

    public function __construct(public int $decisionId, public int $userId) {}

    public function handle(): void
    {
        $decision = Decision::query()->find($this->decisionId);
        $user = User::query()->find($this->userId);
        if (! $decision || ! $user || ! $decision->factoryInstance) {
            return;
        }

        if (! FactoryOperations::for($decision->factoryInstance)->tellDecisionAsker(Actor::human($user), $decision)) {
            $this->release(15);
        }
    }
}
