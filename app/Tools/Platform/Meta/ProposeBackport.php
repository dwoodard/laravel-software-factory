<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** An owner carries proven changes from its factory into the factory's blueprint, as a draft. */
final class ProposeBackport implements FactoryTool
{
    public static function name(): string
    {
        return 'propose_backport';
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
        return 'Propose changes from your factory\'s change log for the blueprint it started from, so every new factory starts with them. Name the change ids from read_factory and say what they improved. It drafts a new blueprint version; a person activates it. Only an agent\'s prompt, duty or tools travel; checks, mission and models stay with the factory.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['change_ids' => $schema->array()->items($schema->integer())->description('Ids from your factory\'s change log.')->required(), 'reason' => $schema->string()->description('What these changes improved, citing outcomes.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['change_ids' => ['required', 'array', 'min:1', 'max:10'], 'change_ids.*' => ['integer'], 'reason' => ['required', 'string', 'max:1000']];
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

        $b = MetaFactory::for($context->factory)->backport(Actor::agent($context->agent), array_values(array_map('intval', $input['change_ids'])), $input['reason']);

        return ['blueprint' => $b->ref(), 'status' => $b->status, 'message' => 'Drafted. A person activates it in Settings, Blueprints.'];
    }
}
