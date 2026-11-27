<?php

namespace App\Tools;

use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\SubagentRun;
use App\Models\ToolCall;
use App\Operations\ApprovalRequired;
use App\Pipeline\PipelineTools;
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
        $name = ToolRegistry::nameOf($tool);

        if ($stop = $this->subagentStop($context)) {
            return $this->finish($context, $name, 'denied', $input, null, $stop, $started);
        }

        // A person pressed Stop. The answer ends at its next step because nothing more runs for it.
        if ($context->conversation && Conversation::query()->whereKey($context->conversation->id)->value('turn_status') === 'stopping') {
            return $this->finish($context, $name, 'denied', $input, null, 'The person stopped this answer. Call no more tools: say in one line where you got to and end your answer.', $started);
        }

        if (! $this->allowed($tool, $context)) {
            return $this->finish($context, $name, 'denied', $input, null, 'This tool is not enabled for this agent.', $started);
        }

        // A pipeline step has a budget of tool calls, counted on the server, so a model that loops stops.
        $budget = (int) config('factory.pipeline.max_tool_calls_per_step');
        $used = $context->stepRun && $budget > 0 ? ToolCall::query()->where('step_run_id', $context->stepRun->id)->where('status', '!=', 'denied')->whereNotIn('tool', ToolCall::CLI_READS)->count() : 0;
        if ($context->stepRun && $budget > 0 && $used >= $budget) {
            return $this->finish($context, $name, 'denied', $input, null, "This step has used all {$budget} of its tool calls. Call no more tools: say in your answer what you did and what is left.", $started);
        }

        // Written before the tool starts, so a worker that dies mid-call leaves a record that recovery can settle.
        $call = $this->begin($context, $name, $input);

        try {
            $result = $tool->handle($context, ToolRegistry::validate($tool, $input));
            // The last call a step may make says so, while there is still a turn to wrap up in.
            $context->stepRun && $budget > 0 && $used + 1 === $budget && $result['note'] = "That was this step's last tool call. Finish now: say what you did and what is left.";

            return $this->finish($context, $name, 'completed', $input, $result, null, $started, $call);
        } catch (ApprovalRequired $e) {
            $this->finish($context, $name, 'approval_required', $input, null, $e->summary, $started, $call);
            // What was asked for and where, so the person sees the exact call and the agent can be told when it is decided.
            // The step that asked ties the wait to its work item.
            // Only the first ask is written, beside what the operation listed for the person (the items it touches).
            $approval = ApprovalRequest::query()->find($e->approvalId);
            if ($approval && ! isset($approval->requested_action['tool'])) {
                $approval->update(['requested_action' => array_filter([
                    'tool' => $name, 'arguments' => $input, 'asked_by' => $context->agent->name, 'conversation' => $context->conversation?->id,
                ]) + (array) $approval->requested_action, 'step_run_id' => $context->stepRun?->id]);
            }

            return [
                'approval_required' => true, 'approval_id' => $e->approvalId, 'summary' => $e->summary,
                'message' => 'A person must approve this in the factory settings before it can happen. Tell them, and try again after they approve.',
            ];
        } catch (ValidationException $e) {
            return $this->finish($context, $name, 'failed', $input, null, 'Invalid arguments: '.collect($e->errors())->flatten()->implode(' '), $started, $call);
        } catch (Throwable $e) {
            return $this->finish($context, $name, 'failed', $input, null, $e->getMessage(), $started, $call);
        }
    }

    /**
     * A subagent stops when it is cancelled, out of time or out of tool calls. This is checked here, on the server, at every
     * tool call. Time spent inside one model call is not interrupted: the job's own timeout (the run's limit plus 30 seconds) ends that.
     */
    private function subagentStop(ToolContext $context): ?string
    {
        $run = $context->subagentRun?->fresh();
        if (! $run) {
            return null;
        }

        if ($run->status !== 'running') {
            return 'This subagent run is no longer running. Stop and report what you have.';
        }

        $limit = match (true) {
            $run->deadline_at !== null && $run->deadline_at->isPast() => 'time',
            ToolCall::query()->where('subagent_run_id', $run->id)->whereNotIn('tool', ToolCall::CLI_READS)->count() >= $run->max_tool_calls => 'tool_calls',
            default => null,
        };

        if ($limit) {
            SubagentRun::query()->whereKey($run->id)->whereNull('limit')->update(['limit' => $limit]);

            return $limit === 'time' ? 'The time limit for this subagent run is over. Stop and report what you have.' : 'The tool call limit for this subagent run is reached. Stop and report what you have.';
        }

        return null;
    }

    public function allowed(FactoryTool $tool, ToolContext $context): bool
    {
        // A subagent only gets the tools it was handed, even if its parent has more.
        if ($context->subagentRun && ! in_array(ToolRegistry::nameOf($tool), $context->subagentRun->tools, true)) {
            return false;
        }
        // A pipeline step only gets its duty's tools, and never bash.
        if (! PipelineTools::allows(ToolRegistry::nameOf($tool), $context->stepRun)) {
            return false;
        }

        return DB::table('factory_agent_tool')
            ->join('factory_tools', 'factory_tools.id', '=', 'factory_agent_tool.tool_id')
            ->where('factory_agent_tool.agent_id', $context->agent->id)->where('factory_agent_tool.enabled', true)
            ->where('factory_tools.name', ToolRegistry::nameOf($tool))->where('factory_tools.version', $tool->version())->where('factory_tools.approved', true)
            ->exists();
    }

    /** @param  array<string, mixed>  $input */
    private function begin(ToolContext $context, string $name, array $input): ToolCall
    {
        return ToolCall::query()->create($this->attributes($context, $name, 'running', $input));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attributes(ToolContext $context, string $name, string $status, array $input): array
    {
        return [
            'factory_id' => $context->factory->id, 'agent_id' => $context->agent->id, 'subagent_run_id' => $context->subagentRun?->id, 'step_run_id' => $context->stepRun?->id, 'conversation_id' => $context->conversation?->id,
            'user_id' => $context->user?->id, 'tool' => $name, 'status' => $status, 'input' => $input ?: null,
        ];
    }

    /**
     * Settles the call that began() wrote, or writes one for a call that never began (a refusal).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $output
     * @return array<string, mixed>
     */
    private function finish(ToolContext $context, string $name, string $status, array $input, ?array $output, ?string $error, float $started, ?ToolCall $call = null): array
    {
        $outcome = ['status' => $status, 'output' => $output, 'error' => $error, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)];
        $call ? $call->update($outcome) : ToolCall::query()->create($this->attributes($context, $name, $status, $input) + $outcome);

        Activity::record($context->factory, "tool.{$status}", "{$context->agent->name} called {$name}: {$status}".($error ? " ({$error})" : ''), $context->user, $context->conversation ? "conversation:{$context->conversation->id}" : null);

        return $status === 'completed' ? ($output ?? []) : ['error' => $error];
    }
}
