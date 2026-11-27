<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\TemplateChanges;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The keeper asks for a capability a blueprint needs that takes code: the template-change job. */
final class RequestCapability implements FactoryTool
{
    public static function name(): string
    {
        return 'request_capability';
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
        return 'Hand a template change to the builder factory: a capability that takes code and is too large to write yourself with build_capability, which is the usual way. Name the new tools (snake_case, not existing ones) and the blueprint agents that should get them (Lead or a member\'s name; all when left out). The builder factory gets a work item and its lead drafts the spec; a person approves the spec, the change is built and reviewed, and once a person accepts and deploys it you land it with land_capability. For tools that exist already, or a harness that only stores records (a collection, such as notes), use change_blueprint instead.';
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
        $change = $ops->request(Actor::agent($context->agent), $input['blueprint'], $input['title'], $input['goal'], array_values($input['tools']), array_values($input['agents'] ?? []));

        return ['template_change' => $ops->present($change), 'message' => 'Requested. The builder drafts the spec; a person approves it. Check progress with list_template_changes, and do not wait for it now.'];
    }
}
