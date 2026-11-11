<?php

namespace App\Tools;

use App\Models\ToolDefinition;
use App\Tools\Platform\CreateCronJob;
use App\Tools\Platform\CreateWorkItem;
use App\Tools\Platform\DeleteCronJob;
use App\Tools\Platform\DeletePage;
use App\Tools\Platform\ListCronJobs;
use App\Tools\Platform\ListPages;
use App\Tools\Platform\ListWorkItems;
use App\Tools\Platform\ReadPage;
use App\Tools\Platform\WritePage;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;

/** The tools this platform ships. The database table records which are approved and which an agent may use. */
final class ToolRegistry
{
    /** @var list<class-string<FactoryTool>> */
    private const TOOLS = [ListWorkItems::class, CreateWorkItem::class, ListPages::class, ReadPage::class, WritePage::class, DeletePage::class, ListCronJobs::class, CreateCronJob::class, DeleteCronJob::class];

    /** @return array<string, FactoryTool> keyed by name */
    public static function all(): array
    {
        $tools = [];
        foreach (self::TOOLS as $class) {
            $tools[$class::name()] = app($class);
        }

        return $tools;
    }

    public static function find(string $name): ?FactoryTool
    {
        return self::all()[$name] ?? null;
    }

    /** Make the database match the code. Built-in tools are approved because they ship with the platform. */
    public static function sync(): void
    {
        foreach (self::all() as $name => $tool) {
            $definition = ToolDefinition::query()->firstOrNew(['name' => $name, 'version' => $tool->version()]);
            $definition->setAttribute('contract', [
                'group' => $tool->group(),
                'description' => $tool->description(),
                'read_only' => $tool->readOnly(),
                'schema' => self::describe($tool),
                'params' => self::params($tool),
            ]);
            $definition->approved = true;
            $definition->save();
        }
    }

    /** @return list<array{name: string, type: string, required: bool}> */
    private static function params(FactoryTool $tool): array
    {
        $rules = $tool->rules();
        $params = [];
        foreach (self::describe($tool) as $name => $type) {
            $params[] = ['name' => (string) $name, 'type' => (string) ($type['type'] ?? 'any'), 'required' => in_array('required', (array) ($rules[$name] ?? []), true)];
        }

        return $params;
    }

    /** @return array<string, mixed> */
    private static function describe(FactoryTool $tool): array
    {
        return collect($tool->schema(new JsonSchemaTypeFactory))->map(fn ($type) => $type->toArray())->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(FactoryTool $tool, array $input): array
    {
        return Validator::validate($input, $tool->rules());
    }
}
