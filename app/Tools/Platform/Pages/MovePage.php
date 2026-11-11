<?php

namespace App\Tools\Platform\Pages;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Moves a page or folder into a folder, or to the top level. */
final class MovePage implements FactoryTool
{
    public static function name(): string
    {
        return 'move_page';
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
        return 'Move a page or folder into a folder, or to the top level. A folder cannot go inside itself.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The page or folder to move.')->required(),
            'parent_id' => $schema->integer()->description('The folder to move it into. Leave out to move it to the top level.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'id' => ['required', 'integer'],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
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

        $page = $ops->pageMove($actor, $ops->pageFind((int) $input['id']), isset($input['parent_id']) ? (int) $input['parent_id'] : null);

        return ['id' => $page->id, 'parent_id' => $page->parent_id];
    }
}
