<?php

namespace App\Tools\Platform\Pages;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Creates a folder for pages. */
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
        return 'Create a folder for pages, at the top level or inside another folder.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('The folder name.')->required(),
            'parent_id' => $schema->integer()->description('The folder to create it in. Leave out for the top level.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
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

        $folder = $ops->pageCreate($actor, ['title' => $input['title'], 'kind' => 'folder', 'parent_id' => $input['parent_id'] ?? null]);

        return ['id' => $folder->id, 'title' => $folder->title];
    }
}
