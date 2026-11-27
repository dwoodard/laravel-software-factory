<?php

namespace App\Tools\Platform\Interface;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** An agent points the person's screen at what it wants them to see. It changes nothing else. */
final class FocusUi implements FactoryTool
{
    public static function name(): string
    {
        return 'focus_ui';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Factory control';
    }

    public function description(): string
    {
        return 'Show the person something in this factory: their open page moves to it. Use it right after you open or change the thing they should look at: a team conversation (C-1), a work item (item:12), a page (page:7), a blueprint (blueprint:dev-team, or blueprint:dev-team:2 for a version) or a change in the factory you own (change:40). It changes nothing else, and never use it to pull the person away from something they did not ask about.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['target' => $schema->string()->description('C-1, item:12, page:7, blueprint:dev-team[:2] or change:40.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['target' => ['required', 'string', 'max:80']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun || $context->stepRun) {
            throw new \RuntimeException('Only an agent talking with the person moves their screen.');
        }

        return FactoryOperations::for($context->factory)->uiFocus(Actor::agent($context->agent), $input['target']) + ['message' => 'Their screen shows it now if they have the factory open.'];
    }
}
