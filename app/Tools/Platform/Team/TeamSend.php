<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\TeamRooms;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Any agent posts into a team conversation, or starts one. It returns at once: answers arrive later as messages. */
final class TeamSend implements FactoryTool
{
    public static function name(): string
    {
        return 'team_send';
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
        return 'Send a message in a team conversation: a shared thread that every member in it reads. To answer in a conversation you were brought into, give its name in conversation (such as "C-1") and leave to out: the answer goes to whoever asked. To start a new one, give a title, no conversation, and in to the handles of the members it is with: it holds them, you and the lead. In to, name the members who must respond, or "all" for everyone in it. Only they are asked to answer; the rest read it later. The lead adds a member to a conversation that is already going by naming its handle in to there. As a member, name one or two teammates at most: a message that names everyone goes to whoever asked. It returns at once and never waits: say in one line what you sent, then end your turn. Answers arrive later as messages. Keep a task in the conversation it came in, and start a new one only for new work.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('The message. Short, and complete on its own.')->required(),
            'to' => $schema->array()->items($schema->string())->description('Handles of the members who must respond, such as ["member-1"], or ["all"]. Needed to start a conversation or to ask someone. Leave it out when you answer: it goes to whoever asked. To answer a person, leave it out or name them.'),
            'conversation' => $schema->string()->description('The conversation to post into, such as "C-1". Leave out to start a new one.'),
            'title' => $schema->string()->description('A short title for a new conversation. Only used when conversation is left out.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:8000'],
            'to' => ['nullable', 'array', 'max:20'],
            'to.*' => ['string', 'max:64'],
            'conversation' => ['nullable', 'string', 'max:16'],
            'title' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot message the team.');
        }

        // Members' turns run for a person: the one in this conversation, or whoever started the run.
        $for = $context->user ?? ($context->stepRun ? FactoryOperations::for($context->factory)->runPerson($context->stepRun) : null)
            ?? throw new \RuntimeException('The team can only be messaged from a conversation or a run.');

        $rooms = TeamRooms::for($context->factory);
        $room = filled($input['conversation'] ?? null) ? $rooms->find((string) $input['conversation']) : null;
        $message = $rooms->send(Actor::agent($context->agent), $room, $input['title'] ?? null, array_values((array) ($input['to'] ?? [])), $input['text'], $for, $context->conversation);

        return ['conversation' => $message->room->ref(), 'title' => $message->room->title, 'to' => $message->recipients(), 'note' => 'Sent. Do not wait and do not guess the answers: they arrive as messages.'];
    }
}
