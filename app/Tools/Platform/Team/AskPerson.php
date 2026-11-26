<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** An agent puts a question to a person, with the choices it can see, and carries on when the answer comes back as a message. */
final class AskPerson implements FactoryTool
{
    public static function name(): string
    {
        return 'ask_person';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Team';
    }

    public function description(): string
    {
        return 'Ask the person a question only they can answer, when you are missing something you need and cannot find out with your tools: a choice between ways to go that changes what you build, or a fact only they know. NEVER ask the person to confirm what they just told you to do. When they say "add a member", "write the page" or "change X", do it now. Do not ask "do you want me to...?", and do not ask for a go-ahead: if a step needs a person\'s approval, the tool says so itself. Give the question and, when there are clear choices, up to 6 short options: the person picks one or writes their own answer. It returns at once and never waits: say in one line what you asked, set your status with team_status to needs-person, and end your turn. The answer arrives later as a message that starts with "[Automatic message:". If the person dismisses the question, do not ask it again unless they say so. Ask one question at a time.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->description('The question, short and complete on its own.')->required(),
            'options' => $schema->array()->items($schema->string())->description('Up to 6 short choices. Leave out for an open question.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:500'],
            'options' => ['nullable', 'array', 'max:6'],
            'options.*' => ['string', 'max:120'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot ask the person. Report what you need in your result.');
        }

        $run = $context->stepRun?->workflowRun;
        $decision = FactoryOperations::for($context->factory)->decisionAsk(Actor::agent($context->agent), $input['question'], $input['options'] ?? [], $context->conversation, $run);

        return ['decision_id' => $decision->id, 'status' => 'pending', 'message' => $run
            ? 'The person has been asked, and the run waits for the answer. End this step now: it runs again with the answer.'
            : 'The person has been asked. Do not wait: end your turn. The answer arrives later as a message.'];
    }
}
