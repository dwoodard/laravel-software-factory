<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Start a new blueprint from an existing one, as a draft. */
final class CloneBlueprint implements FactoryTool
{
    public static function name(): string
    {
        return 'clone_blueprint';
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
        return 'Start a new blueprint from an existing one, as draft version 1 under a new key. Change it afterwards with change_blueprint. A person activates it before any factory can start from it.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['from' => $schema->string()->description('The key of the blueprint to copy.')->required(), 'key' => $schema->string()->description('The new key, a short slug such as notes-team.')->required(), 'name' => $schema->string()->description('A name people read.')->required(), 'description' => $schema->string()->description('One or two sentences on what the team is for.'), 'reason' => $schema->string()->description('Why, in one line a person can check.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['from' => ['required', 'string', 'max:64'], 'key' => ['required', 'string', 'max:64'], 'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:1000'], 'reason' => ['required', 'string', 'max:500']];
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

        $b = MetaFactory::for($context->factory)->blueprintClone(Actor::agent($context->agent), $input['from'], $input['key'], $input['name'], $input['description'] ?? null, $input['reason']);

        return ['blueprint' => $b->ref(), 'status' => $b->status, 'message' => 'Drafted. A person activates it in Settings, Blueprints before any factory starts from it.'];
    }
}
