<?php

namespace App\Tools\Platform\Pages;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Deletes pages or folders, one or many at once. */
final class DeletePage implements FactoryTool
{
    public static function name(): string
    {
        return 'delete_page';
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
        return 'Delete pages or folders. Give id for one, or ids (up to 50) for several in one call. A folder takes everything inside it with it. If any id does not exist, nothing is deleted. Deleting a folder that has items in it needs a person to approve first.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('One page or folder to delete.'),
            'ids' => $schema->array()->items($schema->integer())->description('Several pages or folders to delete together.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'id' => ['required_without:ids', 'nullable', 'integer'],
            'ids' => ['required_without:id', 'nullable', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer'],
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

        $ids = array_values(array_map('intval', $input['ids'] ?? [$input['id']]));
        foreach ($ids as $id) {
            $ops->pageFind($id);
        }

        return ['deleted' => $ops->pagesDelete($actor, $ids), 'requested' => count($ids)];
    }
}
