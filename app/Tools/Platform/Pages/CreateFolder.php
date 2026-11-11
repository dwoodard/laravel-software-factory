<?php

namespace App\Tools\Platform\Pages;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/** Creates folders for pages, one or many at once. */
final class CreateFolder implements FactoryTool
{
    public static function name(): string
    {
        return 'create_folder';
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
        return 'Create folders for pages, at the top level or inside another folder. Give title for one, or items (up to 20) for several in one call. All are created or none.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('The folder name.'),
            'parent_id' => $schema->integer()->description('The folder to create it in. Leave out for the top level.'),
            'items' => $schema->array()->items($schema->object([
                'title' => $schema->string()->description('The folder name.')->required(),
                'parent_id' => $schema->integer()->description('The existing folder to create it in. Leave out for the top level.'),
            ]))->description('Several folders to create together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required_without:items', 'nullable', 'string', 'max:255'],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
            'items' => ['required_without:title', 'nullable', 'array', 'min:1', 'max:20'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.parent_id' => ['sometimes', 'nullable', 'integer'],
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

        $items = $input['items'] ?? [['title' => $input['title'], 'parent_id' => $input['parent_id'] ?? null]];
        $folders = DB::transaction(fn () => array_map(fn (array $item) => $ops->pageCreate($actor, ['title' => $item['title'], 'kind' => 'folder', 'parent_id' => $item['parent_id'] ?? null]), $items));
        $shown = fn ($folder) => ['id' => $folder->id, 'title' => $folder->title];

        return isset($input['items']) ? ['folders' => array_map($shown, $folders)] : $shown($folders[0]);
    }
}
