<?php

namespace App\Tools\Platform\Pages;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Support\Evidence;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/** Creates pages or replaces their HTML, one or many at once. Pages render only in a sandboxed frame, so the HTML cannot reach the app. */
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
        return 'Create pages, or replace the HTML of existing ones. Give title and html for one, or pages (up to 20) for several in one call. All are written or none. Pages are shown to the team in a sandboxed viewer.';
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
            'title' => $schema->string()->description('The page title.'),
            'parent_id' => $schema->integer()->description('The folder for a new page. Leave out for the top level. Ignored when replacing a page.'),
            'html' => $schema->string()->description('The full HTML of the page.'),
            'pages' => $schema->array()->items($schema->object([
                'id' => $schema->integer()->description('The page to replace. Leave out to create a new page.'),
                'title' => $schema->string()->description('The page title.')->required(),
                'html' => $schema->string()->description('The full HTML of the page.')->required(),
                'parent_id' => $schema->integer()->description('The folder for a new page.'),
            ]))->description('Several pages to write together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'id' => ['sometimes', 'nullable', 'integer'],
            'title' => ['required_without:pages', 'nullable', 'string', 'max:255'],
            'html' => ['required_without:pages', 'nullable', 'string', 'max:200000'],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
            'pages' => ['required_without:title', 'nullable', 'array', 'min:1', 'max:20'],
            'pages.*.id' => ['sometimes', 'nullable', 'integer'],
            'pages.*.title' => ['required', 'string', 'max:255'],
            'pages.*.html' => ['required', 'string', 'max:200000'],
            'pages.*.parent_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $actor = Actor::agent($context->agent);

        // What this agent read in this turn is saved with the page, from the record of its tool calls and not from what it says.
        $evidence = Evidence::for($context);
        $write = fn (array $p) => ! empty($p['id'])
            ? $ops->pageUpdate($actor, $ops->pageFind((int) $p['id'], 'page'), ['title' => $p['title'], 'html' => $p['html'], 'evidence' => $evidence])
            : $ops->pageCreate($actor, ['title' => $p['title'], 'kind' => 'page', 'parent_id' => $p['parent_id'] ?? null, 'html' => $p['html'], 'evidence' => $evidence]);
        $shown = fn ($page) => ['id' => $page->id, 'title' => $page->title, 'basis' => Evidence::summary($evidence)];

        if (isset($input['pages'])) {
            return ['pages' => array_map($shown, DB::transaction(fn () => array_map($write, $input['pages'])))];
        }

        return $shown($write($input));
    }
}
