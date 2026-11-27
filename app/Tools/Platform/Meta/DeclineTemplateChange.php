<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\TemplateChanges;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The keeper declines its own template change before anything is built. */
final class DeclineTemplateChange implements FactoryTool
{
    public static function name(): string
    {
        return 'decline_template_change';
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
        return 'Decline a template change that is still a draft: its spec is not approved and nothing was built. Its work item in the builder is dismissed with it. Once a person approves the spec or it is building, only a person stops it. Say why in reason.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The template change id, from list_template_changes.')->required(), 'reason' => $schema->string()->description('Why it is declined.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:500']];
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

        return ['template_change' => $ops->present($ops->decline(Actor::agent($context->agent), (int) $input['id'], $input['reason']))];
    }
}
