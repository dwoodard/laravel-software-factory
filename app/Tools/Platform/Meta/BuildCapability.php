<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\TemplateChanges;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The keeper writes a capability that takes code itself, in the meta-factory's own working copy of this repository. */
final class BuildCapability implements FactoryTool
{
    public static function name(): string
    {
        return 'build_capability';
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
        return 'Start a template change you write yourself: a new harness of tools that needs code, such as notes with their own table. It opens in this meta-factory\'s working copy of the server\'s repository, where you write the code with write_file and edit_file and try it with run_check, following AGENTS.md (each tool in app/Tools/Platform, listed in ToolRegistry, writes through FactoryOperations, a MessagePresenter line, any new table in FactoryInstance::purge, Pest tests with a refusal). Then call submit_capability: the checks must pass, and the person says yes once. A harness that only stores records is a collection instead: use change_blueprint.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['blueprint' => $schema->string()->description('The blueprint key.')->required(), 'title' => $schema->string()->description('A short name, such as Notes harness.')->required(), 'goal' => $schema->string()->description('What the agents can do with it, and how it should behave, complete enough to build from.')->required(), 'tools' => $schema->array()->items($schema->string())->description('The new tool names, such as save_note, list_notes.')->required(), 'agents' => $schema->array()->items($schema->string())->description('Blueprint agents that get the tools: Lead or member names. Leave out for all.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['blueprint' => ['required', 'string', 'max:64'], 'title' => ['required', 'string', 'max:200'], 'goal' => ['required', 'string', 'max:4000'], 'tools' => ['required', 'array', 'min:1', 'max:12'], 'tools.*' => ['string', 'max:41'], 'agents' => ['nullable', 'array', 'max:9'], 'agents.*' => ['string', 'max:80']];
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

        $ops = TemplateChanges::for($context->factory);
        $change = $ops->build(Actor::agent($context->agent), $input['blueprint'], $input['title'], $input['goal'], array_values($input['tools']), array_values($input['agents'] ?? []));

        return ['template_change' => $ops->present($change), 'message' => "CH-{$change->id} is open. If your working copy was never set up, run_check setup first. Write the code there now, try it with run_check, then call submit_capability with id {$change->id}."];
    }
}
