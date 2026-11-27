<?php

namespace App\Tools\Platform\Meta;

use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Where things stand in the meta-factory, in one call: blueprints, drafts, factories, owners and what waits on the person. */
final class FactoryRegistry implements FactoryTool
{
    public static function name(): string
    {
        return 'factory_registry';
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
        return 'Where things stand, in one call: each blueprint with its active version, the drafts waiting for a person and how many factories run on it; each factory with its blueprint version, a newer one, its owner and what it spent today; and how many approvals, questions and drafts wait on the person. Use it to answer "where do things stand" instead of reading each blueprint and factory.';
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
        return MetaFactory::for($context->factory)->registry();
    }
}
