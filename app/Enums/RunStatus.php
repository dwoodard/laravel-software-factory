<?php

namespace App\Enums;

enum RunStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Running = 'running';
    case Waiting = 'waiting';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
