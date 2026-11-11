<?php

namespace App\Tools\Platform\Subagents;

use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** One non-blocking read of a subagent run. It never waits. */
final class GetSubagentRun implements FactoryTool
{
    public static function name(): string
    {
        return 'get_subagent_run';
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
        return 'Read the status and result of a subagent run by its run id. It returns at once. If the status is pending or running, do not poll in a loop: tell the person it is still working.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['run_id' => $schema->integer()->description('The run id returned by delegate_task.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['run_id' => ['required', 'integer', 'min:1']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        try {
            $run = FactoryOperations::for($context->factory)->subagentFind((int) $input['run_id']);
        } catch (OperationException $e) {
            return ['error' => $e->getMessage()];
        }

        return [
            'run_id' => $run->id, 'status' => $run->status, 'partial' => $run->partial, 'limit' => $run->limit,
            'output' => $run->output, 'error' => $run->error,
        ];
    }
}
