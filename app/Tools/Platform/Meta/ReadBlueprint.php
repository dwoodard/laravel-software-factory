<?php

namespace App\Tools\Platform\Meta;

use App\Support\Blueprints;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** One blueprint version in full, with its change log. */
final class ReadBlueprint implements FactoryTool
{
    public static function name(): string
    {
        return 'read_blueprint';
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
        return 'Read a blueprint in full: its team as data (mission, runtime, model, the lead\'s tools and duty, each member with lane, prompt, tools and duty) and its change log. Without a version you get the active one, or the newest when none is active.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['key' => $schema->string()->description('The blueprint key, from list_blueprints.')->required(), 'version' => $schema->integer()->description('A version number. Leave out for the active one.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['key' => ['required', 'string', 'max:64'], 'version' => ['nullable', 'integer', 'min:1']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $b = Blueprints::find($input['key'], isset($input['version']) ? (int) $input['version'] : null);

        return ['blueprint' => ['key' => $b->key, 'version' => $b->version, 'status' => $b->status, 'name' => $b->name, 'description' => $b->description,
            'cloned_from' => $b->cloned_from_key ? "{$b->cloned_from_key} v{$b->cloned_from_version}" : null, 'body' => $b->body], 'changes' => Blueprints::changes($b->key, 20)];
    }
}
