<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead stops what a member is answering right now, so the member can be given something else. */
final class InterruptMember implements FactoryTool
{
    public static function name(): string
    {
        return 'interrupt_member';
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
        return 'Stop what a member is answering now, such as when its work is no longer needed or it has gone the wrong way. The member\'s answer ends at its next step and the work it already saved is kept. Then message it with team_send to give it something else. It does nothing when the member is not answering. Only the team lead can do this.';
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

        return $ops->teamInterrupt(Actor::agent($context->agent), $ops->teamFind($input['member']));
    }
}
