<?php

namespace App\FactoryJobs;

/** Spin up an empty factory from a blueprint. Code only; the keeper runs it with spin_up_factory, a person approves it. */
final class FactorySpinUp extends AgentJob
{
    public static function key(): string
    {
        return 'factory-spin-up';
    }

    public function name(): string
    {
        return 'Spin up an empty factory';
    }

    public function description(): string
    {
        return "Makes one empty factory from a blueprint's active version: its team, tools, duties and lists, and its mission. Input: the blueprint, a name and a mission. A person approves it, and the factory runs no work until a person marks it live.";
    }

    public function free(): bool
    {
        return true;
    }

    public function tool(): string
    {
        return 'spin_up_factory';
    }
}
