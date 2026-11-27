<?php

namespace App\Tools\Platform\Meta;

use App\Operations\Actor;
use App\Operations\TemplateChanges;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The keeper hands a change it wrote to the person: the checks run, and one question asks for their yes. */
final class SubmitCapability implements FactoryTool
{
    public static function name(): string
    {
        return 'submit_capability';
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
        return 'Submit a template change you wrote with build_capability. The project\'s checks run in your working copy (this takes minutes); if one fails you get its output, fix it and submit again. When they pass, the change is committed and the person is asked once, with the diff and the check results on its card. End your turn then: their answer arrives as a message. A yes accepts it; once they pull it onto the server it lands and activates by itself. A no comes back with their reason: change the code and submit again.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The template change, from build_capability.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun || $context->stepRun) {
            throw new \RuntimeException('Only the keeper in its own conversation submits a template change.');
        }

        $ops = TemplateChanges::for($context->factory);
        $change = $ops->submit(Actor::agent($context->agent), (int) $input['id'], $context->conversation);

        return ['status' => 'waiting', 'decision_id' => $change->decision_id, 'template_change' => $ops->present($change), 'message' => "Checks passed. Asked the person (question {$change->decision_id}) to approve CH-{$change->id}. End your turn now; the answer arrives as a message."];
    }
}
