<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\ApprovalWaiting;
use App\Operations\TemplateChanges;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The keeper lands an accepted template change into a draft blueprint version. */
final class LandCapability implements FactoryTool
{
    public static function name(): string
    {
        return 'land_capability';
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
        return 'Land an accepted template change once its tools are on this server. The first call asks the person to approve landing it and stops: wait for their answer. When they say yes, call it again: it drafts the next version of its blueprint with the tools on for the agents it names, and a person activates that version. Refused while the change is not accepted, its tools are not deployed, or the question waits.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The template change id, from list_template_changes.')->required(), 'reason' => $schema->string()->description('A line for the blueprint change log. Leave out for the default.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:500']];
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
        try {
            $change = $ops->land(Actor::agent($context->agent), (int) $input['id'], $input['reason'] ?? null, $context->conversation);
        } catch (ApprovalWaiting $e) {
            return ['status' => 'waiting', 'decision_id' => $e->decisionId, 'message' => $e->getMessage().' End your turn now; the answer arrives as a message.'];
        }

        return ['template_change' => $ops->present($change), 'message' => "Landed as {$change->blueprint_key} v{$change->blueprint_version}, a draft. A person activates it."];
    }
}
