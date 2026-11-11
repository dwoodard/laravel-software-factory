<?php

namespace App\Tools\Platform\Workspace;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Reads part of a file in the project's workspace. */
final class ReadFile implements FactoryTool
{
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
        return 'Read a text file from this project\'s source, with line numbers. Returns up to 200 lines (and about 8 KB) from where you ask. Read the part you need, not the whole file, and do not read the same part twice. Use the line numbers when you cite code.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('The file, such as "app/Models/User.php".')->required(),
            'start_line' => $schema->integer()->description('The first line to read. The default is 1.'),
            'limit' => $schema->integer()->description('How many lines, up to 200. The default is 120.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:500'],
            'start_line' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $workspace = Workspace::for($context->factory->project);

        return ['snapshot' => $workspace->snapshot()] + $workspace->read((string) $input['path'], (int) ($input['start_line'] ?? 1), (int) ($input['limit'] ?? 120));
    }
}
