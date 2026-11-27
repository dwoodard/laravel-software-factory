<?php

namespace App\FactoryJobs;

/** Carry a proven change from a running factory back into its blueprint, as a draft version. */
final class TemplateBackport extends AgentJob
{
    public static function key(): string
    {
        return 'template-backport';
    }

    public function name(): string
    {
        return 'Backport';
    }

    public function description(): string
    {
        return "Carries changes from this owner's factory change log (an agent's prompt, duty or tools) into the blueprint it started from, as a draft version, so every factory after it starts with them. Nothing lands until a person activates the version.";
    }

    public function free(): bool
    {
        return true;
    }

    public function tool(): string
    {
        return 'propose_backport';
    }
}
