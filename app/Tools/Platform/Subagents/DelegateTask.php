<?php

namespace App\Tools\Platform\Subagents;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Starts a one-off subagent for a single task and returns at once. The result is read back with get_subagent_run. */
final class DelegateTask implements FactoryTool
{
    public static function name(): string
    {
        return 'delegate_task';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Subagents';
    }

    public function description(): string
    {
        return 'Start a one-off subagent for one self-contained task. A subagent is not a team member and does not stay: when the person asks for another agent or a new team member, use add_team_member instead. It returns a run id at once and does not wait: finish your turn, and the result arrives later as a message, or read it with get_subagent_run. Give the subagent at least one tool, and only the tools it needs, from the tools you have. It has a limit on tool calls and time, so give it a narrow task. It cannot start subagents of its own.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'prompt' => $schema->string()->description('The task, written so it makes sense with no other context.')->required(),
            'tools' => $schema->array()->items($schema->string())->description('Names of the tools the subagent may use, from the tools you have. At least one is required.')->required(),
            'instructions' => $schema->string()->description('Optional instructions that replace yours for this subagent.'),
            'max_tool_calls' => $schema->integer()->description('Optional lower limit on its tool calls.'),
            'timeout_seconds' => $schema->integer()->description('Optional lower limit on its running time, in seconds.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:8000'],
            'tools' => ['required', 'array', 'min:1', 'max:30'],
            'tools.*' => ['string', 'max:100'],
            'instructions' => ['nullable', 'string', 'max:8000'],
            'max_tool_calls' => ['nullable', 'integer', 'min:1', 'max:100'],
            'timeout_seconds' => ['nullable', 'integer', 'min:5', 'max:3600'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        if ($context->subagentRun) {
            throw new \RuntimeException('A subagent cannot spawn subagents.');
        }

        $run = FactoryOperations::for($context->factory)->subagentSpawn(Actor::agent($context->agent), array_filter([
            'prompt' => $input['prompt'], 'tools' => $input['tools'] ?? [], 'instructions' => $input['instructions'] ?? null,
            'max_tool_calls' => $input['max_tool_calls'] ?? null, 'timeout_seconds' => $input['timeout_seconds'] ?? null,
            'conversation_id' => $context->conversation?->id, 'user_id' => $context->user?->id,
        ], fn ($value) => $value !== null));

        return ['run_id' => $run->id, 'status' => $run->status, 'max_tool_calls' => $run->max_tool_calls, 'timeout_seconds' => $run->timeout_seconds, 'note' => 'Started. Do not wait for it.'];
    }
}
