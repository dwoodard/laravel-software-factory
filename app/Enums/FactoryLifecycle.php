<?php

namespace App\Enums;

enum FactoryLifecycle: string
{
    case Temporary = 'temporary';
    case Persistent = 'persistent';
}
