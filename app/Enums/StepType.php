<?php

namespace App\Enums;

enum StepType: string
{
    case Code = 'code';
    case Ai = 'ai';
    case Human = 'human';
    case Tool = 'tool';
    case Control = 'control';
    case Wait = 'wait';
}
