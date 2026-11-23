<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A member asks another member and returns at once. The teammate's answer arrives later as a message in the asker's conversation. */
final class AskTeammate implements FactoryTool
{
    public static function name(): string
    {
        return 'ask_teammate';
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
        return 'Ask another member of your team a question, or for something from its lane that your own work needs. Use it only when the work calls for it: never for something you can do with your own tools. Write the message so it makes sense on its own: the teammate does not see your conversation. It returns at once and does not wait: say who you asked and what for, then end your turn. The answer arrives later as a message, and you finish your work then. Asking the same teammate again continues your conversation with it, so you can go back and forth. You cannot ask the lead, and you cannot ask anyone while you are answering a teammate yourself.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member' => $schema->string()->description('The handle of the teammate, from the list of teammates in your instructions, such as "member-2".')->required(),
            'message' => $schema->string()->description('What you need from the teammate, with everything it needs to know.')->required(),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'member' => ['required', 'string', 'max:64'],
            'message' => ['required', 'string', 'max:8000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot ask a team member.');
        }
        // The answer needs a conversation to come back to.
        if (! $context->conversation || ! $context->user) {
            throw new \RuntimeException('A teammate can only be asked from a conversation, not from a run. Say in your answer what you would need and from whom.');
        }

        $ops = FactoryOperations::for($context->factory);
        $teammate = $ops->teamFind($input['member']);
        $conversation = $ops->teamAsk(Actor::agent($context->agent), $teammate, $input['message'], $context->conversation, $context->user);

        return ['member' => $teammate->handle, 'conversation' => $conversation->id, 'status' => 'working', 'note' => 'Asked. Do not wait for it and do not guess the answer: it arrives as a message, and you finish your work then.'];
    }
}
