<?php

namespace App\Tools\Platform\Worktrees;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** The lead asks to merge a member's tested branch into the person's main; the person approves it on a card. */
final class MergeToMain implements FactoryTool
{
    public static function name(): string
    {
        return 'merge_to_main';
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
        return "Ask to merge a member's branch into the person's checkout branch (main). The person approves the exact merge on a card; call again with the same member after they approve. "
            .'Only when the Tester has passed the branch, and the member ran the sync-main check and committed everything: the merge only fast-forwards, and the test check runs on the branch first. '
            .'Anything that is not ready is refused with what to do, and nothing changes. It never pushes. After a merge, have every member run sync-main.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->string()->description('The member whose branch to merge, by handle, as list_worktrees shows it.')->required()];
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
        if ($context->subagentRun || $context->stepRun) {
            throw new \RuntimeException('A subagent or a run cannot merge into main. The lead asks in a conversation.');
        }

        return FactoryOperations::for($context->factory)->mainMerge(Actor::agent($context->agent), (string) $input['member']);
    }
}
