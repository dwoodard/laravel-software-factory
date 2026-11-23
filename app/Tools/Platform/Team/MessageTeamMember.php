<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead hands work to a member and returns at once. The member's answer arrives later as a message, or from a run stays with the member. */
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
        return 'Hand one piece of work to one team member in private, or ask it a question. For several members, the whole team, or a chat the person can follow, use team_send instead. Write the message so it makes sense on its own: the member does not see your conversation with the person. It returns at once and does not wait: tell the person who you asked, then end your turn. The answer arrives later as a message. A later handoff to the same member continues your conversation with it. Only for a new piece of work that has nothing to do with the last, set conversation to "new" so the member starts clean. To ask several members, call this once for each. In a scheduled job or other run there is nobody to report to and the answer does not come back: tell the member in the message where to record its result, such as a page. Only the team lead can do this.';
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
            'conversation' => $schema->string()->enum(['continue', 'new'])->description('Use "continue" for a follow-up, a correction, "look again" or anything else about work you already handed this member: it goes into your conversation with it, so the member remembers. Use "new" only when the work has nothing to do with what you handed it before. Leave out to continue.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'member' => ['required', 'string', 'max:64'],
            'message' => ['required', 'string', 'max:8000'],
            'conversation' => ['nullable', 'in:continue,new'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot hand work to a member.');
        }

        $ops = FactoryOperations::for($context->factory);
        $member = $ops->teamFind($input['member']);

        // In a conversation the answer comes back to it. A run has none, so the answer stays with the member.
        if ($context->conversation && $context->user) {
            $conversation = $ops->teamMessage(Actor::agent($context->agent), $member, $input['message'], $context->conversation, $context->user, ($input['conversation'] ?? 'continue') === 'new');

            return ['member' => $member->handle, 'conversation' => $conversation->id, 'status' => 'working', 'note' => 'Handed over. Do not wait for it: the answer arrives as a message.'];
        }

        if (! $context->stepRun) {
            throw new \RuntimeException('Work can only be handed to a member from a conversation with a person, or from a run.');
        }

        $conversation = $ops->teamMessage(Actor::agent($context->agent), $member, $input['message'], null, $ops->runPerson($context->stepRun), false, $ops->runJob($context->stepRun));

        return ['member' => $member->handle, 'conversation' => $conversation->id, 'status' => 'working', 'note' => 'Handed over. This run has no conversation, so the answer will not come back to you: it stays in that conversation with the member. Do not wait for it, and do not say what the member found.'];
    }
}
