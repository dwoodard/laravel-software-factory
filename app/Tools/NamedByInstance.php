<?php

namespace App\Tools;

/** A tool whose name comes from data, such as a collection's notes_save, rather than from its class. */
interface NamedByInstance
{
    public function toolName(): string;
}
