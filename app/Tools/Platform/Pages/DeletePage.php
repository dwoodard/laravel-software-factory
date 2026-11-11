<?php

namespace App\Tools\Platform\Pages;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Deleting a page is allowed. Deleting a folder with content needs a person's approval, enforced by the operation. */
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
        return 'Delete a page or folder. Deleting a folder that contains items needs a person to approve it first.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The page or folder id from list_pages.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $deleted = $ops->pageDelete(Actor::agent($context->agent), $ops->pageFind((int) $input['id']));

        return ['deleted' => $deleted];
    }
}
