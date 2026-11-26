<?php

namespace App\Tools\Platform\Coding;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\WorkingCopy;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** What changed in the working copy: in a run, since the commit the run started from. Read only. */
final class ShowDiff implements FactoryTool
{
    public static function name(): string
    {
        return 'show_diff';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Coding tools';
    }

    public function description(): string
    {
        return 'Show what changed in the working copy, new files included: the files with lines added and removed, and the diff. In a run it is the change since the commit the run started from. A long diff is cut; the file list is always whole.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $run = $context->stepRun?->workflowRun;

        return WorkingCopy::forContext($context->factory, $context->stepRun)->diff($run?->base_commit);
    }
}
