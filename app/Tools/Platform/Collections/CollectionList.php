<?php

namespace App\Tools\Platform\Collections;

use App\Operations\Collections;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists this factory\'s collections and their fields, or one collection's records. */
final class CollectionList implements FactoryTool
{
    public static function name(): string
    {
        return 'collection_list';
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
        return 'Without collection: list this factory\'s collections (notes, logs, checklists its blueprint defines), each with its fields and how many records it has. With collection: list its records, newest change first, with markdown fields cut short (read one record with collection_read for all of it).';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['collection' => $schema->string()->description('A collection key, such as "notes". Leave out to list the collections.'), 'limit' => $schema->integer()->description('At most this many records, 1 to 200. Default 50.'), 'offset' => $schema->integer()->description('Skip this many records first.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['collection' => ['nullable', 'string', 'max:40'], 'limit' => ['nullable', 'integer', 'min:1', 'max:200'], 'offset' => ['nullable', 'integer', 'min:0']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $collections = Collections::for($context->factory);

        return filled($input['collection'] ?? null)
            ? ['collection' => $input['collection'], 'records' => $collections->records($input['collection'], (int) ($input['limit'] ?? 50), (int) ($input['offset'] ?? 0))]
            : ['collections' => $collections->list()];
    }
}
