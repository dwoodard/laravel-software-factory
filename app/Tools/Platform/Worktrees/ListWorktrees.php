<?php

namespace App\Tools\Platform\Worktrees;

use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Workspaces\Worktrees;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists the person's checkout and each agent's own worktree, with its branch, its link and what changed in it. */
final class ListWorktrees implements FactoryTool
{
    public static function name(): string
    {
        return 'list_worktrees';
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
        return "List where this factory's work is: the person's own checkout first, then each agent that works in a worktree of its own, with its branch, "
            .'the link it is served at when a local server serves it, and how many files changed and are not committed. Give the person the link and the branch '
            .'when you ask them to look at an agent\'s work; they merge the branch themselves.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $rows = array_map(fn (array $row): array => array_intersect_key($row, array_flip(['kind', 'name', 'handle', 'made', 'branch', 'url', 'files', 'insertions', 'deletions'])), Worktrees::for($context->factory));

        return ['worktrees' => $rows];
    }
}
