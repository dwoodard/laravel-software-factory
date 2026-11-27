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
        return 'Show what changed in the working copy, new files included: the files with lines added and removed, and the diff. In a run it is the change since the commit the run started from. The file list is always whole. A long diff comes in parts: call again with the from it gives for the next part, or with path for one file.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('Only this file\'s diff, as a path inside the project. The file list stays whole.'),
            'from' => $schema->integer()->min(0)->description('Where in the diff to start, from the "from" a cut diff gave. Leave out for the start.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['path' => 'sometimes|string|max:500', 'from' => 'sometimes|integer|min:0'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $run = $context->stepRun?->workflowRun;

        return WorkingCopy::forContext($context->factory, $context->stepRun, $context->agent)->diff($run?->base_commit, path: isset($input['path']) ? (string) $input['path'] : null, from: (int) ($input['from'] ?? 0));
    }
}
