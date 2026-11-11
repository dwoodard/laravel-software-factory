<?php

namespace App\Tools\Platform\Pages;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Creates or replaces a page. Pages render only in a sandboxed frame, so the HTML cannot reach the app. */
final class WritePage implements FactoryTool
{
    public static function name(): string
    {
        return 'write_page';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Pages';
    }

    public function description(): string
    {
        return 'Create a page, or replace the HTML of an existing one. Pages are shown to the team in a sandboxed viewer.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The page to replace. Leave out to create a new page.'),
            'title' => $schema->string()->description('The page title.')->required(),
            'parent_id' => $schema->integer()->description('The folder for a new page. Leave out for the top level. Ignored when replacing a page.'),
            'html' => $schema->string()->description('The full HTML of the page.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['sometimes', 'nullable', 'integer'], 'title' => ['required', 'string', 'max:255'], 'parent_id' => ['sometimes', 'nullable', 'integer'], 'html' => ['required', 'string', 'max:200000']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $actor = Actor::agent($context->agent);

        $page = ! empty($input['id'])
            ? $ops->pageUpdate($actor, $ops->pageFind((int) $input['id'], 'page'), ['title' => $input['title'], 'html' => $input['html']])
            : $ops->pageCreate($actor, ['title' => $input['title'], 'kind' => 'page', 'parent_id' => $input['parent_id'] ?? null, 'html' => $input['html']]);

        return ['id' => $page->id, 'title' => $page->title];
    }
}
