<?php

namespace App\FactoryJobs;

/** Add a capability that takes code to a blueprint: the template-change job (TemplateChanges). */
final class TemplateChange extends AgentJob
{
    public static function key(): string
    {
        return 'template-change';
    }

    public function name(): string
    {
        return 'Change a template';
    }

    public function description(): string
    {
        return 'Adds one capability that takes code, such as a harness of tools, to a blueprint: draft, build, review, land, activate. The builder factory builds it as a work item; that step costs model use. Nothing lands until a person accepts the change, and nothing starts with it until a person activates the version. Input: the blueprint, a request and the new tools.';
    }

    public function free(): bool
    {
        return false;
    }

    public function tool(): string
    {
        return 'request_capability';
    }
}
