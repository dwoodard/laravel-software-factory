<?php

namespace App\Tools\Platform\Workspace;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists files and folders in the project's workspace. */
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
        return 'List the files and folders of this project\'s source, starting at a folder. Folders end in a slash. Use it to find your way around before reading.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('A folder inside the project, such as "app/Models". Leave out for the top level.'),
            'depth' => $schema->integer()->description('How many levels to show, 1 to 3. The default is 1.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'depth' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $workspace = Workspace::for($context->factory->project);

        $entries = $workspace->list((string) ($input['path'] ?? ''), (int) ($input['depth'] ?? 1));

        return ['snapshot' => $workspace->snapshot(), 'path' => (string) ($input['path'] ?? ''), 'entries' => $entries, 'truncated' => count($entries) >= Workspace::MAX_LIST];
    }
}
