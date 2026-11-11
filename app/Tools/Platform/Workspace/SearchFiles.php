<?php

namespace App\Tools\Platform\Workspace;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Searches the project's workspace for text. */
final class SearchFiles implements FactoryTool
{
    public static function name(): string
    {
        return 'search_files';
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
        return 'Search this project\'s source for text and get matching files and line numbers. Matches are literal text unless you ask for a regular expression.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'pattern' => $schema->string()->description('The text to find.')->required(),
            'path' => $schema->string()->description('Limit the search to this folder or file. Leave out to search everything.'),
            'regex' => $schema->boolean()->description('Treat the pattern as an extended regular expression. The default is false.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'pattern' => ['required', 'string', 'max:200'],
            'path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'regex' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $workspace = Workspace::for($context->factory->project);

        return ['snapshot' => $workspace->snapshot()] + $workspace->search((string) $input['pattern'], (string) ($input['path'] ?? ''), ! ($input['regex'] ?? false));
    }
}
