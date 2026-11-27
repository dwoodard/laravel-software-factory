<?php

namespace App\Tools\Platform\Collections;

use App\Operations\Collections;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Reads one record of a collection in full. */
final class CollectionRead implements FactoryTool
{
    public static function name(): string
    {
        return 'collection_read';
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
        return 'Read one record of a collection in full, with who wrote it, who changed it last and how many times.';
    }

    public function readOnly(): bool
    {
        return true;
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
        return ['record' => Collections::for($context->factory)->read($input['collection'], (int) $input['id'])];
    }
}
