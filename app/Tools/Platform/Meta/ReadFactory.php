<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A factory's team, change log and outcomes. */
final class ReadFactory implements FactoryTool
{
    public static function name(): string
    {
        return 'read_factory';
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
        return 'Read a factory: its team (each agent\'s duty, model, lane, prompt and tools), its change log with ids, and its outcomes over 30 days (work items accepted and rejected, with reasons). An owner reads its own factory with no argument.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['factory' => $schema->string()->description('The factory id or uuid, from list_factories. An owner may leave it out.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['factory' => ['nullable', 'string', 'max:64']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $meta = MetaFactory::for($context->factory);
        $factory = isset($input['factory']) ? $meta->factoryFind($input['factory']) : $meta->ownedBy(Actor::agent($context->agent));

        return $meta->factoryRead($factory);
    }
}
