<?php

namespace App\Tools;

use App\Models\FactoryCollection;
use App\Operations\Actor;
use App\Operations\Collections;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * One of a collection's four tools, named after it: notes_save, notes_list, notes_read and notes_delete for a collection
 * called notes. Every collection's tools are this one reviewed class, built from the collection's definition, so a new
 * collection needs no code: its fields become the save tool's arguments, and every call goes through Collections.
 */
final class CollectionTool implements FactoryTool, NamedByInstance
{
    public const ACTIONS = ['save', 'list', 'read', 'delete'];

    public function __construct(private readonly FactoryCollection $collection, private readonly string $action) {}

    /** Never registered by this name: each instance has its own, from toolName(). */
    public static function name(): string
    {
        return 'collection_tool';
    }

    public function toolName(): string
    {
        return "{$this->collection->key}_{$this->action}";
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return $this->collection->name;
    }

    public function description(): string
    {
        $what = $this->collection->name.($this->collection->about ? " ({$this->collection->about})" : '');
        $fields = implode(', ', array_map(fn (array $f): string => $f['name'].' ('.$f['type'].(! empty($f['required']) ? ', required' : '').')', $this->collection->fields));

        return match ($this->action) {
            'save' => "Save a record in {$what}. Without id it is new and needs every required field; with id, only the fields you give change. Fields: {$fields}. A date is written as 2026-11-27. Never store a secret.",
            'list' => "List the records in {$what}, newest change first, each with its id and who wrote it. Markdown fields are cut short: read one record with {$this->collection->key}_read for all of it. People see and delete them in Settings, {$this->collection->name}.",
            'read' => "Read one record of {$what} in full, with who wrote it, who changed it last and how many times.",
            default => "Delete one record of {$what}. It cannot be undone: delete only what the person asked for or what is plainly wrong.",
        };
    }

    public function readOnly(): bool
    {
        return in_array($this->action, ['list', 'read'], true);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return match ($this->action) {
            'save' => ['id' => $schema->integer()->description('The record to change. Leave out for a new record.')] + array_merge(...array_map(fn (array $f): array => [$f['name'] => (match ($f['type']) {
                'number' => $schema->number(),
                'boolean' => $schema->boolean(),
                default => $schema->string(),
            })->description(ucfirst($f['type']).(! empty($f['required']) ? ', required for a new record' : '').(isset($f['about']) ? ". {$f['about']}" : '.'))], $this->collection->fields)),
            'list' => ['limit' => $schema->integer()->description('At most this many records, 1 to 200. Default 50.'), 'offset' => $schema->integer()->description('Skip this many records first.')],
            default => ['id' => $schema->integer()->description('The record id.')->required()],
        };
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->action) {
            // The values are checked against their types by Collections, which says which field is wrong.
            'save' => ['id' => ['nullable', 'integer']] + array_fill_keys(array_column($this->collection->fields, 'name'), ['nullable']),
            'list' => ['limit' => ['nullable', 'integer', 'min:1', 'max:200'], 'offset' => ['nullable', 'integer', 'min:0']],
            default => ['id' => ['required', 'integer']],
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = Collections::for($context->factory);
        $key = $this->collection->key;

        return match ($this->action) {
            'save' => (function () use ($ops, $context, $input, $key): array {
                $id = isset($input['id']) ? (int) $input['id'] : null;
                $data = array_intersect_key($input, array_flip(array_column($this->collection->fields, 'name')));

                return ['record' => $ops->save(Actor::agent($context->agent), $key, $data, $id), 'saved' => $id === null ? 'new' : 'changed'];
            })(),
            'list' => ['records' => $ops->records($key, (int) ($input['limit'] ?? 50), (int) ($input['offset'] ?? 0))],
            'read' => ['record' => $ops->read($key, (int) $input['id'])],
            default => (function () use ($ops, $context, $input, $key): array {
                $ops->delete(Actor::agent($context->agent), $key, (int) $input['id']);

                return ['deleted' => (int) $input['id']];
            })(),
        };
    }
}
