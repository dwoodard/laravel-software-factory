<?php

namespace App\Tools\Platform\Team;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Tools\ToolRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/** The lead tunes a member: what it is called, what it owns, how it is prompted, which model it runs and which tools it has. */
final class UpdateTeamMember implements FactoryTool
{
    public static function name(): string
    {
        return 'update_team_member';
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
        return 'Change a team member: its lane, its instructions (its full prompt), its name, its model, or its tools. This is the only way to give a member its instructions or lane: a message does not change them. Pass only what you want to change. Switching a tool on for a member needs a person to approve it first. Only the team lead can do this.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member' => $schema->string()->description('The handle of the member, from list_team.')->required(),
            'reason' => $schema->string()->description('Why, in one line a person can check. Needed when you change its prompt, provider, model, reasoning, runtime or tools: those go in the factory\'s change log.'),
            'lane' => $schema->string()->description('The kind of work this member owns, in one or two sentences.'),
            'instructions' => $schema->string()->description('The member\'s full prompt: who it is, how it works and what it must not do. It replaces the prompt it has now: read it first with list_team and prompts set.'),
            'add_instructions' => $schema->string()->description('A paragraph added to the end of the member\'s prompt, keeping the rest as it is. Use it instead of instructions to add a rule or a habit.'),
            'name' => $schema->string()->description('A new display name. The handle stays the same.'),
            'provider' => $schema->string()->description('The model provider, from list_models.'),
            'model' => $schema->string()->description('The model, from list_models.'),
            'reasoning' => $schema->string()->enum(['low', 'medium', 'high'])->description('How much the member thinks.'),
            'runtime' => $schema->string()->enum(['laravel-ai', 'codex-cli', 'claude-cli'])->description('How the member runs: laravel-ai is the factory agent, the others are command line agents. A person must approve a change.'),
            'enable_tools' => $schema->array()->items($schema->string())->description('Tool names to switch on for the member. A person must approve this. A member cannot change code until it has the coding tools, which are '.implode(', ', ToolRegistry::OPT_IN).'. They exist for members even though they are not in your own tool list: when a person asks for a member to write code, have coding access or use the coding tools, pass those names here. Pass list_worktrees with them so the member writes in a git worktree of its own instead of the copy every member shares.'),
            'disable_tools' => $schema->array()->items($schema->string())->description('Tool names to switch off for the member.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'member' => ['required', 'string', 'max:64'],
            'lane' => ['sometimes', 'nullable', 'string', 'max:500'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'add_instructions' => ['sometimes', 'nullable', 'string', 'max:4000', 'prohibits:instructions'],
            'name' => ['sometimes', 'string', 'max:60'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:64'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reasoning' => ['sometimes', 'nullable', Rule::in(['low', 'medium', 'high'])],
            'runtime' => ['sometimes', Rule::in(['laravel-ai', 'codex-cli', 'claude-cli'])],
            'enable_tools' => ['sometimes', 'array', 'max:30'],
            'enable_tools.*' => ['string', 'max:100'],
            'disable_tools' => ['sometimes', 'array', 'max:30'],
            'disable_tools.*' => ['string', 'max:100'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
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
        if (count(array_diff_key($input, ['reason' => 1])) < 2) {
            throw new \RuntimeException('Say what to change: lane, instructions, add_instructions, name, runtime, provider, model, reasoning, enable_tools or disable_tools.');
        }

        $ops = FactoryOperations::for($context->factory);
        $member = $ops->teamFind($input['member']);
        $changed = $ops->teamUpdate(Actor::agent($context->agent), $member, array_diff_key($input, ['member' => 1]));
        $member->refresh();

        return ['member' => $member->handle, 'name' => $member->name, 'lane' => $member->lane] + $changed;
    }
}
