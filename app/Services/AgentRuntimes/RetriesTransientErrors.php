<?php

namespace App\Services\AgentRuntimes;

use App\Models\Agent;
use App\Models\ToolCall;
use App\Tools\ToolRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Models\ConversationMessage;
use RuntimeException;
use Throwable;

/**
 * Two kinds of failure are usually gone a moment later, so the turn is tried again: a local model writing a tool call
 * its server cannot read ("Failed to parse tool call"), and a hosted provider saying it is overloaded. A turn is
 * retried only when that is safe: the failed attempt must not have changed anything, and whatever it left in the
 * conversation is removed first. Overload waits a few seconds longer each time.
 */
final class RetriesTransientErrors
{
    public const ATTEMPTS = 3;

    /**
     * @param  callable(): mixed  $attempt
     */
    public function run(callable $attempt, Agent $agent, ?string $conversationId = null, ?int $subagentRunId = null): mixed
    {
        for ($try = 1; ; $try++) {
            $lastCall = (int) $this->calls($agent, $subagentRunId)->max('id');
            $known = $conversationId ? ConversationMessage::query()->where('conversation_id', $conversationId)->pluck('id')->all() : [];

            try {
                $result = $attempt();

                // A local model can write its tool call as plain text (gpt-oss: "to=functions.name ..."). The call never ran, so the turn is treated as a failed one.
                if (preg_match('/\A\s*to=functions\.\w+/', (string) $result)) {
                    throw new RuntimeException('Failed to parse tool call: the model wrote the call as text.');
                }

                return $result;
            } catch (Throwable $e) {
                $wait = $this->waitFor($e);
                if ($try >= self::ATTEMPTS || $wait === null || $this->changedSomething($agent, $lastCall, $subagentRunId)) {
                    throw $e;
                }

                // Leave the conversation as it was before the failed attempt, so the retry does not show up twice.
                if ($conversationId) {
                    ConversationMessage::query()->where('conversation_id', $conversationId)->whereNotIn('id', $known)->delete();
                }

                $wait > 0 && Sleep::for($wait * $try)->seconds();
            }
        }
    }

    /** The calls this attempt could have made: a subagent's own, or the agent's. A subagent shares its parent's agent record, so the parent's concurrent calls must not count. */
    /** @return Builder<ToolCall> */
    private function calls(Agent $agent, ?int $subagentRunId): Builder
    {
        return $subagentRunId ? ToolCall::query()->where('subagent_run_id', $subagentRunId) : ToolCall::query()->where('agent_id', $agent->id)->whereNull('subagent_run_id');
    }

    /** Seconds to wait before trying again (times the attempt number), or null when this failure is not worth retrying. */
    private function waitFor(Throwable $e): ?int
    {
        return match (true) {
            str_contains($e->getMessage(), 'Failed to parse tool call') => 0,
            $e instanceof ProviderOverloadedException => 3,
            default => null,
        };
    }

    /** True when the failed attempt ran a tool that changes things. Replaying that could do it twice. */
    private function changedSomething(Agent $agent, int $afterId, ?int $subagentRunId): bool
    {
        return $this->calls($agent, $subagentRunId)->where('id', '>', $afterId)->where('status', 'completed')->pluck('tool')
            ->contains(fn (string $tool) => ToolRegistry::find($tool)?->readOnly() === false);
    }
}
