<?php

namespace App\Tools\Platform\Team;

use App\Models\Agent;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/** Any agent sets its own one-line status, which the person sees on the team and the other agents see in list_team. */
final class TeamStatus implements FactoryTool
{
    public static function name(): string
    {
        return 'team_status';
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
        return 'Set your own one-line status, which the person sees on your team card and the other agents see with list_team. state is one of: working (you are doing the work now), waiting (you asked someone and are waiting for the answer), needs-person (only the person can unblock you: say what you need), done (what you were asked is finished), idle (nothing to do). text says in a few words what, such as "Asked the team for their lanes" or "Routes page written". Set it when it changes, not on every turn. It changes nothing else and tells nobody: to ask for something, send a message.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'state' => $schema->string()->enum(Agent::STATES)->description('Where you stand.')->required(),
            'text' => $schema->string()->description('A few words on what, shown next to the state.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'state' => ['required', Rule::in(Agent::STATES)],
            'text' => ['nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent has no status on the team.');
        }

        $agent = FactoryOperations::for($context->factory)->teamStatus(Actor::agent($context->agent), $input['state'], $input['text'] ?? null);

        return ['state' => $agent->status_state, 'text' => $agent->status_text];
    }
}
