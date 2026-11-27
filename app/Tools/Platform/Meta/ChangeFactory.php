<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** An owner changes the factory it owns. A person approves the exact change. */
final class ChangeFactory implements FactoryTool
{
    public static function name(): string
    {
        return 'change_factory';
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
        return 'Change the factory you own: its mission, or one agent\'s prompt (instructions), lane or model. Cite the outcomes behind it in reason. A person approves the exact change before it happens, and it is written in that factory\'s change log. You cannot give tools, checks or budget, or switch a runtime.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['mission' => $schema->string()->description('A new mission for the factory.'), 'agent' => $schema->string()->description('The handle of the agent to change, from read_factory.'), 'instructions' => $schema->string()->description("The agent's whole new prompt."), 'lane' => $schema->string()->description("The agent's new lane."), 'model' => $schema->string()->description('A model for the agent, on its runtime.'), 'reason' => $schema->string()->description('Why, citing work item ids or change ids.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['mission' => ['nullable', 'string', 'max:2000'], 'agent' => ['nullable', 'string', 'max:64'], 'instructions' => ['nullable', 'string', 'max:20000'], 'lane' => ['nullable', 'string', 'max:500'], 'model' => ['nullable', 'string', 'max:120'], 'reason' => ['required', 'string', 'max:1000']];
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

        return MetaFactory::for($context->factory)->factoryChange(Actor::agent($context->agent), $input, $input['reason']);
    }
}
