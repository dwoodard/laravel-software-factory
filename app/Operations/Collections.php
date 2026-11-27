<?php

namespace App\Operations;

use App\Models\CollectionRecord;
use App\Models\FactoryCollection;
use App\Models\FactoryInstance;
use App\Tools\CollectionTool;
use App\Tools\ToolRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A factory's collections: harnesses that only store records, defined as data. A blueprint defines each collection's
 * fields; a person's start or upgrade of a factory gives them to it; its agents save, list, read and delete records
 * through four tools named after the collection (notes_save, notes_list, notes_read, notes_delete), on for its lead. This one reviewed class is all the code every collection runs, so a new one needs
 * no code and no deploy. Every write is recorded as a FactoryEvent.
 */
final class Collections
{
    /** What a field may hold. */
    public const TYPES = ['text', 'markdown', 'number', 'boolean', 'date'];

    /** The shared tools collections had before each got its own. A blueprint that still names them has them dropped. */
    public const LEGACY_TOOLS = ['collection_list', 'collection_read', 'collection_save', 'collection_delete'];

    /** Names a field cannot take: each record already has them. */
    private const RESERVED = ['id', 'created_by', 'updated_by', 'update_count', 'created_at', 'updated_at'];

    private const TEXT_MAX = 500;

    private function __construct(private readonly FactoryInstance $factory) {}

    public static function for(FactoryInstance $factory): self
    {
        return new self($factory);
    }

    /**
     * Collection definitions as a blueprint may store them. Refuses a bad key, an unknown type or too many of anything.
     *
     * @return list<array{key: string, name: string, about?: string, fields: list<array{name: string, type: string, required?: bool, about?: string}>}>
     */
    public static function define(mixed $collections): array
    {
        $max = (int) config('factory.collections.max_per_factory');
        $maxFields = (int) config('factory.collections.max_fields');
        if (! is_array($collections) || ! array_is_list($collections) || count($collections) > $max) {
            throw new OperationException('invalid', "Collections are a list of at most {$max}.");
        }
        $keys = [];

        return array_map(function (mixed $c) use (&$keys, $maxFields): array {
            $c = (array) $c;
            if ($unknown = array_diff(array_keys($c), ['key', 'name', 'about', 'fields'])) {
                throw new OperationException('invalid', 'A collection does not have: '.implode(', ', $unknown).'. It has: key, name, about, fields.');
            }
            $key = (string) ($c['key'] ?? '');
            if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key)) {
                throw new OperationException('invalid', 'A collection key is lowercase letters, digits and underscores, starting with a letter, at most 40 characters, such as "notes".');
            }
            if (in_array($key, $keys, true)) {
                throw new OperationException('invalid', "Two collections are called \"{$key}\".");
            }
            // Its tools are named after it, so they must not take a name the platform's own tools have.
            if ($taken = array_intersect(array_map(fn (string $a): string => "{$key}_{$a}", CollectionTool::ACTIONS), array_keys(ToolRegistry::all()))) {
                throw new OperationException('invalid', "A collection called \"{$key}\" would make tools that exist already: ".implode(', ', $taken).'. Pick another key.');
            }
            $keys[] = $key;
            $name = trim((string) ($c['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 80) {
                throw new OperationException('invalid', "Collection {$key} needs a name of at most 80 characters.");
            }
            $about = trim((string) ($c['about'] ?? ''));
            if (mb_strlen($about) > 500) {
                throw new OperationException('invalid', "Collection {$key}'s about is at most 500 characters.");
            }
            $fields = $c['fields'] ?? null;
            if (! is_array($fields) || ! array_is_list($fields) || $fields === [] || count($fields) > $maxFields) {
                throw new OperationException('invalid', "Collection {$key} needs a list of 1 to {$maxFields} fields.");
            }
            $names = [];
            $fields = array_map(function (mixed $f) use ($key, &$names): array {
                $f = (array) $f;
                if ($unknown = array_diff(array_keys($f), ['name', 'type', 'required', 'about'])) {
                    throw new OperationException('invalid', 'A field does not have: '.implode(', ', $unknown).'. It has: name, type, required, about.');
                }
                $name = (string) ($f['name'] ?? '');
                if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name) || in_array($name, self::RESERVED, true) || in_array($name, $names, true)) {
                    throw new OperationException('invalid', "Collection {$key} has a bad field name \"{$name}\": lowercase letters, digits and underscores, unique, and not one of ".implode(', ', self::RESERVED).'.');
                }
                $names[] = $name;
                if (! in_array($f['type'] ?? null, self::TYPES, true)) {
                    throw new OperationException('invalid', "Field {$key}.{$name} needs a type: ".implode(', ', self::TYPES).'.');
                }
                $about = trim((string) ($f['about'] ?? ''));

                return array_filter(['name' => $name, 'type' => $f['type'], 'required' => ! empty($f['required']) ?: null, 'about' => $about !== '' ? Str::limit($about, 200, '') : null], fn (mixed $v): bool => $v !== null);
            }, $fields);

            return array_filter(['key' => $key, 'name' => $name, 'about' => $about !== '' ? $about : null, 'fields' => $fields], fn (mixed $v): bool => $v !== null);
        }, $collections);
    }

    /**
     * Give the factory the collections a blueprint defines: new ones are made and existing ones take the new fields. A
     * collection the blueprint no longer has is kept with its records: removing data is never a side effect. A person does
     * this, by starting or upgrading the factory.
     *
     * @param  list<array<string, mixed>>  $definitions  as define() returns them
     * @return list<string> what changed, one line each
     */
    public function apply(Actor $actor, array $definitions, string $why): array
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', "Only a person gives a factory collections, by starting or upgrading it from a blueprint. Propose them in the blueprint's collections.");
        }
        $changed = [];
        foreach (self::define($definitions) as $d) {
            $collection = FactoryCollection::query()->firstOrNew(['factory_id' => $this->factory->id, 'key' => $d['key']]);
            $new = ! $collection->exists;
            $collection->fill(['name' => $d['name'], 'about' => $d['about'] ?? null, 'fields' => $d['fields']]);
            if ($new || $collection->isDirty()) {
                $collection->save();
                $changed[] = ($new ? 'collection added: ' : 'collection changed: ').$d['name'];
            }
            $this->grantTools($collection);
        }
        $changed && FactoryOperations::for($this->factory)->record($actor, 'collection.defined', ucfirst(implode('; ', $changed))." ({$why})");

        return $changed;
    }

    /**
     * Register a collection's four tools and switch them on for the lead, the way a blueprint's lead tools are. A tool the
     * lead already has, on or off, keeps its setting, so a person who switched one off is not overruled by an upgrade.
     */
    public function grantTools(FactoryCollection $collection): void
    {
        $ids = ToolRegistry::syncCollection($collection);
        $lead = $this->factory->lead();
        if (! $lead) {
            return;
        }
        $missing = array_diff($ids, $lead->tools()->pluck('factory_tools.id')->all());
        $missing && $lead->tools()->attach(array_fill_keys($missing, ['enabled' => true]));
    }

    /**
     * What an agent is told about its factory's collections: each one's tools, and where people see them, so it can
     * answer "how do I see these notes?". Empty when the factory has none.
     */
    public static function promptNote(int $factoryId): string
    {
        $collections = FactoryCollection::query()->where('factory_id', $factoryId)->orderBy('id')->get(['key', 'name']);
        if ($collections->isEmpty()) {
            return '';
        }

        return "This factory keeps these collections. Its agents use each one's own tools. The people here see each one in Settings, on its own tab named after it (also in Cmd+K), where they read and delete records. When someone asks how to see or manage them, point them there.\n"
            .$collections->map(fn (FactoryCollection $c): string => "- {$c->name}: {$c->key}_save, {$c->key}_list, {$c->key}_read, {$c->key}_delete. People see it in Settings, {$c->name}.")->implode("\n");
    }

    /** @return list<array{key: string, name: string, about: ?string, fields: list<array<string, mixed>>, records: int}> */
    public function list(): array
    {
        return array_values(FactoryCollection::query()->where('factory_id', $this->factory->id)->withCount('records')->orderBy('id')->get()
            ->map(fn (FactoryCollection $c): array => ['key' => $c->key, 'name' => $c->name, 'about' => $c->about, 'fields' => $c->fields, 'records' => (int) $c->records_count])->all());
    }

    public function find(string $key): FactoryCollection
    {
        return FactoryCollection::query()->where('factory_id', $this->factory->id)->where('key', $key)->first()
            ?? throw new OperationException('not_found', "This factory has no collection \"{$key}\". It has: ".(implode(', ', array_column($this->list(), 'key')) ?: 'none').'.');
    }

    /**
     * A collection's records, newest change first. Markdown fields are cut short for an agent (it reads one record for all
     * of it); a person's Settings tab asks for them in full.
     *
     * @return list<array<string, mixed>>
     */
    public function records(string $key, int $limit = 50, int $offset = 0, bool $full = false): array
    {
        $collection = $this->find($key);
        $markdown = array_column(array_filter($collection->fields, fn (array $f): bool => $f['type'] === 'markdown'), 'name');

        return array_values($collection->records()->orderByDesc('updated_at')->orderByDesc('id')->offset(max(0, $offset))->limit(max(1, min(200, $limit)))->get()
            ->map(function (CollectionRecord $r) use ($markdown, $full): array {
                $view = $this->present($r);
                foreach ($full ? [] : $markdown as $name) {
                    isset($view[$name]) && $view[$name] = Str::limit((string) $view[$name], 200);
                }

                return $view;
            })->all());
    }

    /** @return array<string, mixed> */
    public function read(string $key, int $id): array
    {
        return $this->present($this->record($key, $id));
    }

    /**
     * Write a record. Without an id it is new and needs every required field; with one, only the fields given change.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the record as read() returns it
     */
    public function save(Actor $actor, string $key, array $data, ?int $id = null): array
    {
        $collection = $this->find($key);
        $values = $this->values($collection, $data, partial: $id !== null);

        $record = DB::transaction(function () use ($actor, $collection, $values, $id, $key) {
            if ($id !== null) {
                $record = $this->record($key, $id, lock: true);
                $record->update(['data' => $values + $record->data, 'updated_by' => $actor->name(), 'update_count' => $record->update_count + 1]);

                return $record;
            }
            FactoryCollection::query()->whereKey($collection->id)->lockForUpdate()->first();
            $max = (int) config('factory.collections.max_records');
            if ($collection->records()->count() >= $max) {
                throw new OperationException('denied', "{$collection->name} holds at most {$max} records. Delete one before saving another.");
            }

            return $collection->records()->create(['factory_id' => $this->factory->id, 'data' => $values, 'created_by' => $actor->name()]);
        });
        FactoryOperations::for($this->factory)->record($actor, 'collection.saved', "{$collection->name} record {$record->id} ".($id !== null ? 'changed' : 'saved').': '.Str::limit($this->title($collection, $record), 80), "collection:{$key}");

        return $this->present($record->refresh());
    }

    public function delete(Actor $actor, string $key, int $id): void
    {
        $collection = $this->find($key);
        $record = $this->record($key, $id);
        $title = $this->title($collection, $record);
        $record->delete();
        FactoryOperations::for($this->factory)->record($actor, 'collection.deleted', "{$collection->name} record {$id} deleted: ".Str::limit($title, 80), "collection:{$key}");
    }

    private function record(string $key, int $id, bool $lock = false): CollectionRecord
    {
        $collection = $this->find($key);

        return $collection->records()->whereKey($id)->when($lock, fn ($q) => $q->lockForUpdate())->first()
            ?? throw new OperationException('not_found', "{$collection->name} has no record {$id}. List the collection to see the ids.");
    }

    /**
     * The values a save may store, each checked against its field's type.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(FactoryCollection $collection, array $data, bool $partial): array
    {
        $fields = array_column($collection->fields, null, 'name');
        if ($unknown = array_diff(array_keys($data), array_keys($fields))) {
            throw new OperationException('invalid', "{$collection->name} has no field ".implode(', ', $unknown).'. Its fields are: '.implode(', ', array_keys($fields)).'.');
        }
        if (! $partial && ($missing = array_keys(array_filter($fields, fn (array $f): bool => ! empty($f['required']) && blank($data[$f['name']] ?? null))))) {
            throw new OperationException('invalid', "{$collection->name} needs ".implode(', ', $missing).'.');
        }
        $out = [];
        $max = (int) config('factory.collections.max_markdown');
        foreach ($data as $name => $value) {
            $f = $fields[$name];
            if ($value === null || $value === '') {
                if (! empty($f['required'])) {
                    throw new OperationException('invalid', "{$collection->name} needs {$name}.");
                }
                $out[$name] = null;

                continue;
            }
            $out[$name] = match ($f['type']) {
                'text' => is_scalar($value) && mb_strlen((string) $value) <= self::TEXT_MAX ? trim((string) $value) : $this->bad($name, 'text of at most '.self::TEXT_MAX.' characters'),
                'markdown' => is_string($value) && mb_strlen($value) <= $max ? $value : $this->bad($name, "markdown of at most {$max} characters"),
                'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? $value + 0 : $this->bad($name, 'a number'),
                'boolean' => is_bool($value) ? $value : $this->bad($name, 'true or false'),
                'date' => is_string($value) && $this->isDate($value) ? $value : $this->bad($name, 'a date such as 2026-11-27'),
                // A stored definition always has a known type; one that does not is refused rather than stored unchecked.
                default => $this->bad($name, 'of a type this server does not know: '.$f['type']),
            };
        }

        return $out;
    }

    private function bad(string $field, string $what): never
    {
        throw new OperationException('invalid', "{$field} is {$what}.");
    }

    private function isDate(string $value): bool
    {
        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && Carbon::createFromFormat('Y-m-d', $value)?->format('Y-m-d') === $value;
        } catch (Throwable) {
            return false;
        }
    }

    /** The first text field's value, or the record's number: how a record is named in the activity log. */
    private function title(FactoryCollection $collection, CollectionRecord $record): string
    {
        foreach ($collection->fields as $f) {
            if ($f['type'] === 'text' && filled($record->data[$f['name']] ?? null)) {
                return (string) $record->data[$f['name']];
            }
        }

        return "#{$record->id}";
    }

    /** @return array<string, mixed> */
    private function present(CollectionRecord $r): array
    {
        return ['id' => $r->id, ...$r->data, 'created_by' => $r->created_by, 'updated_by' => $r->updated_by, 'update_count' => $r->update_count,
            'created_at' => $r->created_at?->toIso8601String(), 'updated_at' => $r->updated_at?->toIso8601String()];
    }
}
