<?php

namespace App\Tools;

use App\Models\ToolCall;
use App\Operations\ApprovalRequired;
use App\Services\Activity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs one tool call for an agent. This is the single gate: the tool must be registered, approved and
 * enabled for this agent, its input must validate, and every attempt is recorded, including refusals.
 */
class ToolExecutor
{
    /**
     * What the model is told. Errors are reported as data and never thrown at the model.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function execute(FactoryTool $tool, ToolContext $context, array $input): array
    {
        $started = microtime(true);
        $name = $tool::name();

        if (! $this->allowed($tool, $context)) {
            return $this->finish($context, $name, 'denied', $input, null, 'This tool is not enabled for this agent.', $started);
        }

        try {
            $result = $tool->handle($context, ToolRegistry::validate($tool, $input));

            return $this->finish($context, $name, 'completed', $input, $result, null, $started);
        } catch (ApprovalRequired $e) {
            $this->finish($context, $name, 'approval_required', $input, null, $e->summary, $started);

            return [
                'approval_required' => true, 'approval_id' => $e->approvalId, 'summary' => $e->summary,
                'message' => 'A person must approve this in the factory settings before it can happen. Tell them, and try again after they approve.',
            ];
        } catch (ValidationException $e) {
            return $this->finish($context, $name, 'failed', $input, null, 'Invalid arguments: '.collect($e->errors())->flatten()->implode(' '), $started);
        } catch (Throwable $e) {
            return $this->finish($context, $name, 'failed', $input, null, $e->getMessage(), $started);
        }
    }

    public function allowed(FactoryTool $tool, ToolContext $context): bool
    {
        return DB::table('lsf_agent_tool')
            ->join('lsf_tools', 'lsf_tools.id', '=', 'lsf_agent_tool.tool_id')
            ->where('lsf_agent_tool.agent_id', $context->agent->id)->where('lsf_agent_tool.enabled', true)
            ->where('lsf_tools.name', $tool::name())->where('lsf_tools.version', $tool->version())->where('lsf_tools.approved', true)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $output
     * @return array<string, mixed>
     */
    private function finish(ToolContext $context, string $name, string $status, array $input, ?array $output, ?string $error, float $started): array
    {
        ToolCall::query()->create([
            'factory_id' => $context->factory->id, 'agent_id' => $context->agent->id, 'conversation_id' => $context->conversation?->id,
            'user_id' => $context->user?->id, 'tool' => $name, 'status' => $status, 'input' => $input ?: null, 'output' => $output, 'error' => $error,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        Activity::record($context->factory, "tool.{$status}", "{$context->agent->name} called {$name}: {$status}".($error ? " ({$error})" : ''), $context->user, $context->conversation ? "conversation:{$context->conversation->id}" : null);

        return $status === 'completed' ? ($output ?? []) : ['error' => $error];
    }
}
