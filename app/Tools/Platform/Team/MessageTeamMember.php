<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead hands work to a member and returns at once. The member's answer arrives later as a message. */
final class MessageTeamMember implements FactoryTool
{
    public static function name(): string
    {
        return 'message_team_member';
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
        return 'Hand work to a team member, or ask it a question. Write the message so it makes sense on its own: the member does not see your conversation with the person. It returns at once and does not wait: tell the person who you asked, then end your turn. The answer arrives later as a message. To ask several members, call this once for each. Only the team lead can do this.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member' => $schema->string()->description('The handle of the member, from list_team, such as "member-1".')->required(),
            'message' => $schema->string()->description('What you want the member to do or answer, with everything it needs to know.')->required(),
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
        // The answer has to come back to a conversation, and a turn runs in a person's name.
        if ($context->subagentRun || ! $context->conversation || ! $context->user) {
            throw new \RuntimeException('Work can only be handed to a member from a conversation with a person.');
        }

        $ops = FactoryOperations::for($context->factory);
        $member = $ops->teamFind($input['member']);
        $conversation = $ops->teamMessage(Actor::agent($context->agent), $member, $input['message'], $context->conversation, $context->user);

        return ['member' => $member->handle, 'conversation' => $conversation->id, 'status' => 'working', 'note' => 'Handed over. Do not wait for it: the answer arrives as a message.'];
    }
}
