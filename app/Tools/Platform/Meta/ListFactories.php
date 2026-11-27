<?php

namespace App\Tools\Platform\Meta;

use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The factories the meta-factory reaches. */
final class ListFactories implements FactoryTool
{
    public static function name(): string
    {
        return 'list_factories';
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
        return 'List the factories this meta-factory reaches: each with its project, the blueprint version it is on, a newer active version when there is one, and its owner when it has one.';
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
        return ['factories' => MetaFactory::for($context->factory)->factoryList()];
    }
}
