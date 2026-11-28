<?php

namespace App\Tools\Platform\Coding;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Commits the agent's own worktree, so it hands over a clean branch without waiting on a person. */
final class CommitWork implements FactoryTool
{
    public static function name(): string
    {
        return 'commit_work';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Coding tools';
    }

    public function description(): string
    {
        return 'Commit everything you changed in your own worktree as one commit on your branch, with a one-line message in the project\'s commit style. Files that usually hold secrets are left out. '
            .'Use it instead of git add and git commit in bash, which wait for a person. Commit in small steps, and before you report work done.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['message' => $schema->string()->description('A one-line commit message, such as "feat(health): add the ping endpoint".')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['message' => ['required', 'string', 'max:200']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return FactoryOperations::forContext($context)->codeCommit(Actor::agent($context->agent), (string) $input['message']);
    }
}
