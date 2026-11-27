<?php

namespace App\Tools\Platform\Meta;

use App\Support\Blueprints;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The blueprints new factories start from, with each version and its status. */
final class ListBlueprints implements FactoryTool
{
    public static function name(): string
    {
        return 'list_blueprints';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Meta factory';
    }

    public function description(): string
    {
        return 'List the blueprints new factories start from: each key with its versions and which one is active. A draft does nothing until a person activates it.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $by = [];
        foreach (Blueprints::all() as $b) {
            $by[$b->key] ??= ['key' => $b->key, 'name' => $b->name, 'description' => $b->description, 'active' => null, 'versions' => []];
            $by[$b->key]['versions'][] = ['version' => $b->version, 'status' => $b->status, 'by' => $b->created_by];
            $b->status === 'active' && $by[$b->key]['active'] = $b->version;
            $by[$b->key]['name'] = $b->name;
        }

        return ['blueprints' => array_values($by)];
    }
}
