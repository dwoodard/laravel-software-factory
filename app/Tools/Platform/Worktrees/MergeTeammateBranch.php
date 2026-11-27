<?php

namespace App\Tools\Platform\Worktrees;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Brings a teammate's committed branch into the agent's own worktree, so it can run the project's checks on that work. */
final class MergeTeammateBranch implements FactoryTool
{
    public static function name(): string
    {
        return 'merge_teammate_branch';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Worktrees';
    }

    public function description(): string
    {
        return "Bring a teammate's committed work into your own worktree, to run the project's checks on it there. Commit your own changes with commit_work first: a worktree with uncommitted changes is refused. "
            .'Their uncommitted changes do not come with it: they are listed under not_brought, so ask them to commit when those matter. A merge that clashes changes nothing and names the files. '
            .'To only look at their work, use show_diff or read_file with worktree set to their handle instead.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->string()->description("The teammate's handle, as list_worktrees shows it.")->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['member' => ['required', 'string', 'max:100']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return FactoryOperations::forContext($context)->worktreeMerge(Actor::agent($context->agent), (string) $input['member']);
    }
}
