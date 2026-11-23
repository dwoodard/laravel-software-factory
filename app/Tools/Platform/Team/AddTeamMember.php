<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Support\AgentPresets;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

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
        return 'Add a lasting agent to your team. Use this whenever the person asks for another agent, a new agent, a team member, or to spin one up. If the role matches a preset, pass the preset and it gets a tested name, lane and prompt. Otherwise give it a short name and a lane (one or two sentences on the work it owns) when you know them. A lane is what tells the member which work is its own. It returns the handle to address the member by. Only the team lead can do this, and a team has a limited number of members.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('A short name for the member, such as "API keeper". Leave out to get "Member 1", "Member 2" and so on.'),
            'lane' => $schema->string()->description('The kind of work this member owns, in one or two sentences. Leave out if the person has not said.'),
            'preset' => $schema->string()->enum(array_keys(AgentPresets::all()))->description('A ready role that gives the member its name, lane and prompt: '.collect(AgentPresets::all())->map(fn (array $p, string $key) => "{$key} ({$p['name']})")->implode(', ').'. Use one whenever the request matches, such as code-review for a code reviewer.'),
            'instructions' => $schema->string()->description('Optional full prompt for the member. Leave out to use the preset\'s prompt, or the general factory prompt.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:60'],
            'lane' => ['nullable', 'string', 'max:500'],
            'preset' => ['nullable', Rule::in(array_keys(AgentPresets::all()))],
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
        // A run has nobody watching, and a lead that could not do its work there has added the same member again and again.
        if ($context->stepRun) {
            throw new \RuntimeException('A member can only be added in a conversation with a person, not in a scheduled job or other run. Use the members the team has: call list_team.');
        }

        $member = FactoryOperations::for($context->factory)->teamAdd(Actor::agent($context->agent), $input);

        return ['handle' => $member->handle, 'name' => $member->name, 'lane' => $member->lane, 'note' => $member->lane ? 'Added. Give it work with team_send.' : 'Added. It has no lane yet: give it one with update_team_member, so the team knows which work is its own.'];
    }
}
