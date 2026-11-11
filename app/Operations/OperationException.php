<?php

namespace App\Operations;

use RuntimeException;

class OperationException extends RuntimeException
{
    /** @param 'not_found'|'invalid'|'denied' $reason */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
