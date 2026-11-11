<?php

namespace App\Services\AgentRuntimes;

use App\Models\Agent;
use App\Models\ToolCall;
use App\Tools\ToolRegistry;
use Laravel\Ai\Models\ConversationMessage;
use Throwable;

/**
 * Now and then a local model writes a tool call its server cannot read ("Failed to parse tool call"). Asking again
 * usually works, so the turn is retried. It is retried only when that is safe: the failed attempt must not have
 * changed anything, and whatever it left in the conversation is removed first.
 */
final class RetriesToolParseErrors
{
    public const ATTEMPTS = 3;

    /**
     * @param  callable(): mixed  $attempt
     */
    public function run(callable $attempt, Agent $agent, ?string $conversationId = null): mixed
    {
        for ($try = 1; ; $try++) {
            $lastCall = (int) ToolCall::query()->where('agent_id', $agent->id)->max('id');
            $known = $conversationId ? ConversationMessage::query()->where('conversation_id', $conversationId)->pluck('id')->all() : [];

            try {
                return $attempt();
            } catch (Throwable $e) {
                if ($try >= self::ATTEMPTS || ! str_contains($e->getMessage(), 'Failed to parse tool call') || $this->changedSomething($agent, $lastCall)) {
                    throw $e;
                }

                // Leave the conversation as it was before the failed attempt, so the retry does not show up twice.
                if ($conversationId) {
                    ConversationMessage::query()->where('conversation_id', $conversationId)->whereNotIn('id', $known)->delete();
                }
            }
        }
    }

    /** True when the failed attempt ran a tool that changes things. Replaying that could do it twice. */
    private function changedSomething(Agent $agent, int $afterId): bool
    {
        return ToolCall::query()->where('agent_id', $agent->id)->where('id', '>', $afterId)->where('status', 'completed')->pluck('tool')
            ->contains(fn (string $tool) => ToolRegistry::find($tool)?->readOnly() === false);
    }
}
