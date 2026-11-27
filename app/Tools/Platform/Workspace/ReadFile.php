<?php

namespace App\Tools\Platform\Workspace;

use App\Operations\OperationException;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Reads text files from the project's workspace, one or several at once. */
final class ReadFile implements FactoryTool
{
    /** The most bytes of file text one batch returns in all. */
    private const BATCH_BYTES = 12000;

    public static function name(): string
    {
        return 'read_file';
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
        return 'Read text files from this project\'s source, with line numbers. Give path for one file (up to 200 lines, about 8 KB), or files (up to 8) to read several in one call. Several files share one size budget, so each shows less. Read the part you need and do not read the same part twice.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('One file, such as "app/Models/User.php".'),
            'worktree' => $schema->string()->description("A teammate's handle, to read its worktree as it is now instead of your own copy. It never changes it."),
            'start_line' => $schema->integer()->description('The first line to read. The default is 1.'),
            'limit' => $schema->integer()->description('How many lines, up to 200. The default is 120.'),
            'files' => $schema->array()->items($schema->object([
                'path' => $schema->string()->description('The file.')->required(),
                'start_line' => $schema->integer()->description('The first line to read. The default is 1.'),
                'limit' => $schema->integer()->description('How many lines. The default is 120.'),
            ]))->description('Several files to read together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'worktree' => ['sometimes', 'nullable', 'string', 'max:100'],
            'path' => ['required_without:files', 'nullable', 'string', 'max:500'],
            'start_line' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
            'files' => ['required_without:path', 'nullable', 'array', 'min:1', 'max:8'],
            'files.*.path' => ['required', 'string', 'max:500'],
            'files.*.start_line' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'files.*.limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $workspace = WorkingCopy::readerOf($context->factory, $context->stepRun, $context->agent, isset($input['worktree']) ? (string) $input['worktree'] : null);

        if (! isset($input['files'])) {
            return ['snapshot' => $workspace->snapshot()] + $workspace->read((string) $input['path'], (int) ($input['start_line'] ?? 1), (int) ($input['limit'] ?? 120));
        }

        // Several files share one budget, so a batch never costs more context than a single large read.
        $each = max(1500, intdiv(self::BATCH_BYTES, count($input['files'])));
        $files = [];
        foreach ($input['files'] as $file) {
            try {
                $files[] = $workspace->read((string) $file['path'], (int) ($file['start_line'] ?? 1), (int) ($file['limit'] ?? 120), $each);
            } catch (OperationException $e) {
                $files[] = ['path' => (string) $file['path'], 'error' => $e->getMessage()];
            }
        }

        return ['snapshot' => $workspace->snapshot(), 'files' => $files];
    }
}
