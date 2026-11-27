<?php

namespace App\Services\AgentRuntimes;

use App\Models\Agent;
use App\Models\ToolCall;
use App\Tools\ToolRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Models\ConversationMessage;
use RuntimeException;
use Throwable;

/**
 * Two kinds of failure are usually gone a moment later, so the turn is tried again: a local model writing a tool call
 * its server cannot read ("Failed to parse tool call"), and a hosted provider saying it is overloaded. A turn is
 * retried only when that is safe: the failed attempt must not have changed anything, and whatever it left in the
 * conversation is removed first. Overload waits a few seconds longer each time.
 *
 * An attempt that did change something is never replayed, because that would do it twice. When the caller gives a way
 * to carry on, the agent is instead told which of its calls already ran and asked to finish from there, so it sees the
 * failure and deals with it instead of the person getting an error.
 */
final class RetriesTransientErrors
{
    public const ATTEMPTS = 3;

    /**
     * @param  callable(): mixed  $attempt
     * @param  (callable(string): mixed)|null  $carryOn  runs the turn again with a note for the agent about what already happened
     */
    public function run(callable $attempt, Agent $agent, ?string $conversationId = null, ?int $subagentRunId = null, ?callable $carryOn = null): mixed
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
                $changed = $this->changedSomething($agent, $lastCall, $subagentRunId);
                // After a change, only an unreadable tool call is carried on from, and only when the caller can do that.
                if ($try >= self::ATTEMPTS || $wait === null || ($changed && ($carryOn === null || $wait !== 0))) {
                    throw $e;
                }
                if ($changed) {
                    $note = $this->note($agent, $lastCall, $subagentRunId);
                    $attempt = fn () => $carryOn($note);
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

    /** What the agent is told before it carries on: the calls that ran, with what they returned, and that they must not be made again. */
    private function note(Agent $agent, int $afterId, ?int $subagentRunId): string
    {
        $ran = $this->calls($agent, $subagentRunId)->where('id', '>', $afterId)->where('status', 'completed')->orderBy('id')->limit(8)->get()
            ->map(fn (ToolCall $c) => '- '.$c->tool.'('.Str::limit((string) json_encode($c->input), 200).') returned '.Str::limit((string) json_encode($c->output), 200))->implode("\n");

        return "[Automatic note: your first try at this message stopped because you wrote a tool call that could not be read. These calls from that try already ran and their results stand. Do not make them again:\n{$ran}\nCarry on from there. Do only what is still missing, write any further tool call carefully, then answer the person.]";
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
            ->contains(fn (string $tool) => ToolRegistry::find($tool, $agent->factoryInstance)?->readOnly() === false);
    }
}
