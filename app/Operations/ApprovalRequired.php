<?php

namespace App\Operations;

use RuntimeException;

/** An agent tried a consequential operation that no person has approved yet. */
class ApprovalRequired extends RuntimeException
{
    public function __construct(public readonly int $approvalId, public readonly string $summary)
    {
        parent::__construct("Approval required (#{$approvalId}): {$summary}");
    }
}
