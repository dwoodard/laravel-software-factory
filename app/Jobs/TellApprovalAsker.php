<?php

namespace App\Jobs;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A person often decides an approval while the agent that asked is still finishing the answer it asked in. That
 * conversation takes no message then, so this waits for the answer to end and tells the agent the decision.
 */
class TellApprovalAsker implements ShouldQueue
{
    use Queueable;

    /** About ten minutes of waiting, which is longer than most answers. After that the person can tell the agent. */
    public int $tries = 40;

    public function __construct(public int $approvalId, public int $userId, public bool $approved) {}

    public function handle(): void
    {
        if (! $this->tell()) {
            $this->release(15);
        }
    }

    /** False while the conversation that asked is still answering. */
    public function tell(): bool
    {
        $approval = ApprovalRequest::query()->find($this->approvalId);
        $user = User::query()->find($this->userId);
        // An agent that made the call again by itself has used the approval up, and needs no telling.
        if (! $approval || ! $user || ! $approval->factoryInstance || $approval->status !== ($this->approved ? 'approved' : 'denied')) {
            return true;
        }

        return FactoryOperations::for($approval->factoryInstance)->tellAsker(Actor::human($user), $approval, $this->approved);
    }
}
