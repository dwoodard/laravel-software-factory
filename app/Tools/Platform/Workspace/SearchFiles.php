<?php

namespace App\Tools\Platform\Workspace;

use App\Operations\OperationException;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Searches the project's workspace for text, one pattern or several. */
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
        return 'Search this project\'s source for text and get matching files and line numbers. Give pattern for one search, or patterns (up to 5) to run several in one call. Matches are literal text unless you ask for regular expressions.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'pattern' => $schema->string()->description('The text to find.'),
            'worktree' => $schema->string()->description("A teammate's handle, to read its worktree as it is now instead of your own copy. It never changes it."),
            'patterns' => $schema->array()->items($schema->string())->description('Several texts to find, each searched separately.'),
            'path' => $schema->string()->description('Limit the search to this folder or file. Leave out to search everything.'),
            'regex' => $schema->boolean()->description('Treat the patterns as extended regular expressions. The default is false.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'worktree' => ['sometimes', 'nullable', 'string', 'max:100'],
            'pattern' => ['required_without:patterns', 'nullable', 'string', 'max:200'],
            'patterns' => ['required_without:pattern', 'nullable', 'array', 'min:1', 'max:5'],
            'patterns.*' => ['string', 'max:200'],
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
        $workspace = WorkingCopy::readerOf($context->factory, $context->stepRun, $context->agent, isset($input['worktree']) ? (string) $input['worktree'] : null);

        $path = (string) ($input['path'] ?? '');
        $literal = ! ($input['regex'] ?? false);

        if (! isset($input['patterns'])) {
            return ['snapshot' => $workspace->snapshot()] + $workspace->search((string) $input['pattern'], $path, $literal);
        }

        $each = max(5, intdiv(Workspace::MAX_MATCHES, count($input['patterns'])));
        $results = [];
        foreach ($input['patterns'] as $pattern) {
            try {
                $found = $workspace->search((string) $pattern, $path, $literal);
                $results[] = ['pattern' => (string) $pattern, 'matches' => array_slice($found['matches'], 0, $each), 'truncated' => $found['truncated'] || count($found['matches']) > $each];
            } catch (OperationException $e) {
                $results[] = ['pattern' => (string) $pattern, 'error' => $e->getMessage()];
            }
        }

        return ['snapshot' => $workspace->snapshot(), 'results' => $results];
    }
}
