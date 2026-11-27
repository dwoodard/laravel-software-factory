<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\Conversation;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;

/**
 * Keeps a long conversation inside the model's context window. The older messages are summarized by the agent's own
 * model, and from then on the agent is given that summary in place of them. Nothing is deleted: a person still sees
 * every message. An agent on a CLI runtime is compacted too: its summary is written by its own CLI, and its next turn
 * starts a fresh CLI session that is given the summary and the newest messages instead of the long old session.
 */
final class Compaction
{
    /** The newest messages are never summarized, so the agent still has the last exchange word for word. */
    public const KEEP = 2;

    private const PROMPT = <<<'TXT'
You write the running summary of a working conversation between a person and an AI agent, so the agent can carry on after the older messages are removed from its memory.

Write only the summary. Keep, in this order: what the person wants and any decisions they made, what was done and found (with file paths, page titles and ids, and names exactly as written), and what is still open. Leave out greetings and anything that was corrected later. Use short plain lines. Never invent anything that is not in the text.
TXT;

    public function __construct(private LaravelAiRuntime $runtime) {}

    /** @return array{window: int, compact_at_pct: int, force_at_pct: int, bar: string, compaction: bool, chat_lines: int} */
    public static function settings(Agent $agent): array
    {
        $window = $agent->runtime === 'laravel-ai' ? config('factory.default_context_window') : config('factory.cli_context_window');
        $context = ((array) $agent->context) + ['window' => $window, 'compact_at_pct' => 70, 'force_at_pct' => 90, 'bar' => 'inline', 'compaction' => true, 'chat_lines' => 0];

        return ['window' => (int) $context['window'], 'compact_at_pct' => (int) $context['compact_at_pct'], 'force_at_pct' => (int) $context['force_at_pct'], 'bar' => (string) $context['bar'], 'compaction' => (bool) $context['compaction'],
            // How many lines of each message this agent's chat shows before "Show all". Zero shows everything.
            'chat_lines' => max(0, (int) $context['chat_lines'])];
    }

    /**
     * The messages the agent is still given word for word: those after the last compaction.
     *
     * @return Collection<int, ConversationMessage>
     */
    public static function live(Conversation $conversation): Collection
    {
        return ConversationMessage::query()->where('conversation_id', $conversation->id)->whereIn('role', ['user', 'assistant'])
            ->when($conversation->compacted_through, fn ($q, $through) => $q->where('id', '>', $through))
            ->orderBy('id')->get();
    }

    /** About how many tokens the agent is sent, estimated from length: its prompt, the summary and the live messages. */
    public static function tokens(Conversation $conversation, Agent $agent): int
    {
        $chars = self::live($conversation)->sum(fn (ConversationMessage $m) => mb_strlen((string) $m->content))
            + mb_strlen((string) $conversation->summary) + mb_strlen((string) $agent->instructions);

        return (int) ceil($chars / 4);
    }

    /** Whether the conversation has reached a threshold: "force" (the next answer waits), "soon" (after this answer) or null. */
    public static function due(Conversation $conversation, Agent $agent): ?string
    {
        $settings = self::settings($agent);
        if (! $settings['compaction']) {
            return null;
        }

        $pct = self::tokens($conversation, $agent) / max(1, $settings['window']) * 100;

        return match (true) {
            $pct >= $settings['force_at_pct'] => 'force',
            $pct >= $settings['compact_at_pct'] => 'soon',
            default => null,
        };
    }

    /**
     * Summarize everything but the newest messages. Returns false when there is nothing to summarize yet.
     * The marker only moves if nobody else moved it meanwhile, so two compactions cannot both apply.
     */
    public function compact(Conversation $conversation): bool
    {
        $agent = $conversation->agent;
        if (! $agent) {
            return false;
        }

        $live = self::live($conversation);
        // The cut falls after an answer, so what the agent keeps always starts with a message to it.
        $older = $live->slice(0, max(0, $live->count() - self::KEEP))->values();
        while ($older->isNotEmpty() && $older->last()->role !== 'assistant') {
            $older->pop();
        }
        if ($older->isEmpty()) {
            return false;
        }

        $budget = max(4000, self::settings($agent)['window'] * 2);
        $each = max(400, (int) floor($budget / $older->count()));
        $transcript = ($conversation->summary ? "Summary so far:\n{$conversation->summary}\n\nNewer messages:\n" : '')
            .$older->map(fn (ConversationMessage $m) => ($m->role === 'user' ? 'Person' : 'Agent').': '.Str::limit(trim((string) $m->content), $each))->implode("\n\n");

        // A copy that is not saved has no team and no tools: it only writes the summary.
        $writer = $agent->replicate();
        $writer->instructions = self::PROMPT;
        $runtime = $agent->runtime === 'laravel-ai' ? $this->runtime : app(AgentRuntimeRegistry::class)->for($agent->runtime);
        $summary = trim($runtime->run($writer, $transcript));
        if ($summary === '') {
            return false;
        }

        $before = $conversation->compacted_through;

        // A CLI's long session is let go: its next turn starts a fresh one, given the summary in its place.
        return DB::table('factory_conversations')->where('id', $conversation->id)
            ->when($before, fn ($q) => $q->where('compacted_through', $before), fn ($q) => $q->whereNull('compacted_through'))
            ->update(['summary' => $summary, 'compacted_through' => $older->last()->id] + ($agent->runtime === 'laravel-ai' ? [] : ['external_session_id' => null])) === 1;
    }

    /**
     * What a fresh CLI session is told first about a compacted conversation: the summary and the newest messages word for
     * word, which the old session held and the new one does not. Empty when the conversation was never compacted.
     */
    public static function carryOver(Conversation $conversation): string
    {
        if (trim((string) $conversation->summary) === '') {
            return '';
        }
        $newest = self::live($conversation)->map(fn (ConversationMessage $m) => ($m->role === 'user' ? 'Person' : 'You').': '.Str::limit(trim((string) $m->content), 4000))->implode("\n\n");

        return "[Note from the factory, not from the person. This conversation was compacted, so you start a fresh session here. Summary of the earlier part, which you no longer have word for word:\n{$conversation->summary}"
            .($newest !== '' ? "\n\nThe newest messages, word for word:\n{$newest}" : '').']';
    }
}
