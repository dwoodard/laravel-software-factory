<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead takes a member off the team. A person approves it first. */
final class RemoveTeamMember implements FactoryTool
{
    public static function name(): string
    {
        return 'remove_team_member';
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
        return 'Remove a member from your team for good, when the person asks for it. A person must approve it before it happens. Its conversations are kept. Only the team lead can do this.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->string()->description('The handle of the member, from list_team.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['member' => ['required', 'string', 'max:64']];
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

        $ops = FactoryOperations::for($context->factory);
        $member = $ops->teamFind($input['member']);
        $ops->teamRemove(Actor::agent($context->agent), $member);

        return ['removed' => $member->handle];
    }
}
