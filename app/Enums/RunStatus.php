<?php

namespace App\Enums;

enum RunStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Running = 'running';
    case Waiting = 'waiting';
    case Completed = 'completed';
    // A pipeline run that packaged its change although a criterion still failed, so a person sees the attempt.
    case CompletedWithFailures = 'completed_with_failures';
    // A pipeline run whose developer changed nothing.
    case NoChange = 'no_change';
    // A work item whose change set waits for a person.
    case InReview = 'in_review';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
