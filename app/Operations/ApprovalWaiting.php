<?php

namespace App\Operations;

use RuntimeException;

/** An operation stopped to ask the person, and goes on only after their answer. The tool tells the agent to wait. */
final class ApprovalWaiting extends RuntimeException
{
    public function __construct(public readonly int $decisionId, string $message)
    {
        parent::__construct($message);
    }
}
