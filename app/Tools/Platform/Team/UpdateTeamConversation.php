<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\TeamRooms;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead renames a team conversation, or closes, archives or reopens it, as a person can from the client. */
final class UpdateTeamConversation implements FactoryTool
{
    public static function name(): string
    {
        return 'update_team_conversation';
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
        return 'Rename a team conversation, or set its status: closed when the work in it is done, archived to take it out of the list, open to bring it back. It is kept either way, and a new message in it opens it again, so do not post in a conversation you just closed or archived. Only the lead can do this.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation' => $schema->string()->description('The conversation, such as "C-1".')->required(),
            'status' => $schema->string()->enum(['open', 'closed', 'archived'])->description('The new status. Leave out to only rename.'),
            'title' => $schema->string()->description('A new short title. Leave out to keep the title.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'conversation' => ['required', 'string', 'max:16'],
            'status' => ['nullable', 'string', 'in:open,closed,archived'],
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
            throw new \RuntimeException('A subagent cannot change a team conversation.');
        }

        $rooms = TeamRooms::for($context->factory);
        $room = $rooms->update(Actor::agent($context->agent), $rooms->find((string) $input['conversation']), ['title' => $input['title'] ?? null, 'status' => $input['status'] ?? null]);

        return ['conversation' => $room->ref(), 'title' => $room->title, 'status' => $room->status];
    }
}
