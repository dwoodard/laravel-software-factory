<?php

namespace App\Tools\Platform;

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
            'html' => $schema->string()->description('The full HTML of the page.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['sometimes', 'nullable', 'integer'], 'title' => ['required', 'string', 'max:255'], 'html' => ['required', 'string', 'max:200000']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $values = ['title' => $input['title'], 'html' => $input['html'], 'updated_by' => $context->agent->name];

        if (! empty($input['id'])) {
            $page = $context->factory->pages()->where('kind', 'page')->whereKey($input['id'])->first() ?? throw new \RuntimeException('No such page in this factory.');
            $page->update($values);
        } else {
            $page = $context->factory->pages()->create($values + ['kind' => 'page']);
        }

        return ['id' => $page->id, 'title' => $page->title];
    }
}
