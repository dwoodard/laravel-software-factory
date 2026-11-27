<?php

namespace App\Tools\Platform\Collections;

use App\Operations\Actor;
use App\Operations\Collections;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Saves a new record in a collection, or changes one. */
final class CollectionSave implements FactoryTool
{
    public static function name(): string
    {
        return 'collection_save';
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
        return 'Save a record in one of this factory\'s collections. Without id it is new and needs every required field; with id, only the fields you give change. data holds the values by field name: call collection_list first to see the fields and their types (text, markdown, number, boolean, date as 2026-11-27). Never store a secret.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['collection' => $schema->string()->description('The collection key, such as "notes".')->required(), 'data' => $schema->object()->description('The values by field name.')->required(), 'id' => $schema->integer()->description('The record to change. Leave out for a new record.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['collection' => ['required', 'string', 'max:40'], 'data' => ['required', 'array'], 'id' => ['nullable', 'integer']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $id = isset($input['id']) ? (int) $input['id'] : null;

        return ['record' => Collections::for($context->factory)->save(Actor::agent($context->agent), $input['collection'], (array) $input['data'], $id), 'saved' => $id === null ? 'new' : 'changed'];
    }
}
