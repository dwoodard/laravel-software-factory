<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The meta-factory opens a factory it reaches on the person's screen. */
final class FactoryOpen implements FactoryTool
{
    public static function name(): string
    {
        return 'factory_open';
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
        return "Open a factory this meta-factory reaches: you get its address, and the person's open page goes there. Use it when the person asks to see a factory, or right after you spin one up.";
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['factory' => $schema->string()->description('The factory id or uuid, from factory_registry or list_factories.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['factory' => ['required', 'string', 'max:64']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot do this. Report what you need in your result.');
        }

        $meta = MetaFactory::for($context->factory);

        return $meta->open(Actor::agent($context->agent), $meta->factoryFind($input['factory']));
    }
}
