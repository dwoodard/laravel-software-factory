<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Draft the next version of a blueprint with parts of it replaced. */
final class ChangeBlueprint implements FactoryTool
{
    public static function name(): string
    {
        return 'change_blueprint';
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
        return 'Draft the next version of a blueprint. Give only what changes: mission, runtime, model, lead_duty, lead_instructions, lead_tools, owner, members or collections (each a whole list: read_blueprint first and send it back changed). A member may name its own runtime and model; without them it runs on the blueprint\'s. lead_duty is one of none, planner, developer, tester or reviewer. A harness that only stores records, such as notes, is a collection: {key, name, about, fields: [{name, type: text|markdown|number|boolean|date, required}]}, and the lead gets its own tools named after it (notes_save, notes_list, notes_read, notes_delete) and a Settings tab, with no code. Each call makes a new draft with your reason in its change log. A person activates it; running factories move to it only when a person upgrades them.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['key' => $schema->string()->description('The blueprint key.')->required(), 'changes' => $schema->object()->description('Top-level parts to replace: mission, runtime, model, lead_duty, lead_instructions, lead_tools, owner, members, collections, and optionally name and description.')->required(), 'reason' => $schema->string()->description('Why, in one line a person can check.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['key' => ['required', 'string', 'max:64'], 'changes' => ['required', 'array'], 'reason' => ['required', 'string', 'max:500']];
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

        $b = MetaFactory::for($context->factory)->blueprintChange(Actor::agent($context->agent), $input['key'], (array) $input['changes'], $input['reason']);

        return ['blueprint' => $b->ref(), 'status' => $b->status, 'message' => 'Drafted. A person activates it in Settings, Blueprints.'];
    }
}
