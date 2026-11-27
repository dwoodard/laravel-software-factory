<?php

namespace App\Tools\Platform\Workspace;

use App\Operations\OperationException;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists files and folders in the project's workspace, for one folder or several. */
final class ListFiles implements FactoryTool
{
    public static function name(): string
    {
        return 'list_files';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Workspace';
    }

    public function description(): string
    {
        return 'List the files and folders of this project\'s source. Folders end in a slash. Give path for one folder, or paths (up to 8) to list several in one call. Use it to find your way around before reading.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'worktree' => $schema->string()->description("A teammate's handle, to read its worktree as it is now instead of your own copy. It never changes it."),
            'path' => $schema->string()->description('A folder inside the project, such as "app/Models". Leave out for the top level.'),
            'paths' => $schema->array()->items($schema->string())->description('Several folders to list together.'),
            'depth' => $schema->integer()->description('How many levels to show, 1 to 3. The default is 1.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'worktree' => ['sometimes', 'nullable', 'string', 'max:100'],
            'path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'paths' => ['sometimes', 'nullable', 'array', 'min:1', 'max:8'],
            'paths.*' => ['string', 'max:500'],
            'depth' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $workspace = WorkingCopy::readerOf($context->factory, $context->stepRun, $context->agent, isset($input['worktree']) ? (string) $input['worktree'] : null);

        $depth = (int) ($input['depth'] ?? 1);

        if (! isset($input['paths'])) {
            $entries = $workspace->list((string) ($input['path'] ?? ''), $depth);

            return ['snapshot' => $workspace->snapshot(), 'path' => (string) ($input['path'] ?? ''), 'entries' => $entries, 'truncated' => count($entries) >= Workspace::MAX_LIST];
        }

        $each = max(15, intdiv(Workspace::MAX_LIST, count($input['paths'])));
        $results = [];
        foreach ($input['paths'] as $path) {
            try {
                $entries = $workspace->list((string) $path, $depth);
                $results[] = ['path' => (string) $path, 'entries' => array_slice($entries, 0, $each), 'truncated' => count($entries) > $each];
            } catch (OperationException $e) {
                $results[] = ['path' => (string) $path, 'error' => $e->getMessage()];
            }
        }

        return ['snapshot' => $workspace->snapshot(), 'results' => $results];
    }
}
