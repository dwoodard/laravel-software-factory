<?php

namespace App\Tools\Platform\WorkItems;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/** Creates work items from a conversation, one or many at once. */
final class CreateWorkItem implements FactoryTool
{
    public static function name(): string
    {
        return 'create_work_item';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Work items';
    }

    public function description(): string
    {
        return 'Create work items for this factory from what has been discussed. Give title (and description) for one, or items (up to 20) for several in one call. All are created or none. They are not started automatically.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('A short title.'),
            'description' => $schema->string()->description('What needs to be done and any context.'),
            'items' => $schema->array()->items($schema->object([
                'title' => $schema->string()->description('A short title.')->required(),
                'description' => $schema->string()->description('What needs to be done and any context.'),
            ]))->description('Several work items to create together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required_without:items', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'items' => ['required_without:title', 'nullable', 'array', 'min:1', 'max:20'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['sometimes', 'nullable', 'string', 'max:20000'],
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

        $items = $input['items'] ?? [['title' => $input['title'], 'description' => $input['description'] ?? null]];
        $created = DB::transaction(fn () => array_map(fn (array $item) => $ops->workItemCreate($actor, [
            'title' => $item['title'], 'description' => $item['description'] ?? null, 'conversation_id' => $context->conversation?->id,
        ]), $items));
        $shown = fn ($item) => ['id' => $item->id, 'title' => $item->title, 'status' => $item->status];

        return isset($input['items']) ? ['work_items' => array_map($shown, $created)] : ['work_item' => $shown($created[0])];
    }
}
