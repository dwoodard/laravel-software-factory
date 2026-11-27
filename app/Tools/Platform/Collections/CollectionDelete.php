<?php

namespace App\Tools\Platform\Collections;

use App\Operations\Actor;
use App\Operations\Collections;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Deletes one record of a collection. */
final class CollectionDelete implements FactoryTool
{
    public static function name(): string
    {
        return 'collection_delete';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Collections';
    }

    public function description(): string
    {
        return 'Delete one record of a collection. It cannot be undone: delete only what the person asked for or what is plainly wrong.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['collection' => $schema->string()->description('The collection key.')->required(), 'id' => $schema->integer()->description('The record id.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['collection' => ['required', 'string', 'max:40'], 'id' => ['required', 'integer']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        Collections::for($context->factory)->delete(Actor::agent($context->agent), $input['collection'], (int) $input['id']);

        return ['deleted' => (int) $input['id'], 'collection' => $input['collection']];
    }
}
