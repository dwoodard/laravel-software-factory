<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead adds a member to its team. The member is a durable agent with its own conversations, settings and tools. */
final class AddTeamMember implements FactoryTool
{
    public static function name(): string
    {
        return 'add_team_member';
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
        return 'Add a member to your team for a kind of work that will come up again. Give it a short name and a lane: one or two sentences on the work it owns. It returns the handle to address the member by. Only the team lead can do this, and a team has a limited number of members, so check list_team first and do not add a member for a one-off task.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A short name for the member, such as "API keeper".')->required(),
            'lane' => $schema->string()->description('The kind of work this member owns, in one or two sentences.')->required(),
            'instructions' => $schema->string()->description('Optional full prompt for the member. Leave out to give it the general factory prompt.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'lane' => ['required', 'string', 'max:500'],
            'instructions' => ['nullable', 'string', 'max:8000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot change the team.');
        }

        $member = FactoryOperations::for($context->factory)->teamAdd(Actor::agent($context->agent), $input);

        return ['handle' => $member->handle, 'name' => $member->name, 'lane' => $member->lane, 'note' => 'Added. Hand it work with message_team_member.'];
    }
}
