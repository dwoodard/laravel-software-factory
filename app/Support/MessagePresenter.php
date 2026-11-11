<?php

namespace App\Support;

use App\Models\Conversation;
use App\Workspaces\Workspace;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;

/**
 * Turns a stored conversation message into what the Agent pane shows: the reply text, the tools the agent used
 * (from the SDK's structured steps, never parsed out of text) and file citations that were checked against the
 * project's workspace. The agent's reasoning is stored with the message but is never sent to the browser.
 */
final class MessagePresenter
{
    /** Transport markers some local models leak into their text, such as <|channel|>. Hidden from display only. */
    private const LEAK = '/<\|[a-z_]+\|>/i';

    private const CITATION = '/(?<![\w\/.\-])((?:[\w.\-]+\/)*[\w.\-]*\w\.[A-Za-z0-9]{1,8})(?::(\d+)(?:[-–‑](\d+))?|\s*\((?:lines?\s*)?(\d+)\s*[-–‑]\s*(\d+)\))?/u';

    private ?Workspace $workspace;

    public function __construct(Conversation $conversation)
    {
        $workspace = Workspace::for($conversation->factoryInstance->project);
        $this->workspace = $workspace->exists() ? $workspace : null;
    }

    /** The text without anything from the first leaked transport marker on. */
    public static function stripLeak(string $text): string
    {
        return preg_match(self::LEAK, $text) ? trim((string) preg_replace('/<\|.*$/s', '', $text)) : $text;
    }

    /**
     * @param  array<int|string, string>  $authors  user names by id
     * @return array<string, mixed>|null null when the message should not be shown
     */
    public function present(ConversationMessage $message, array $authors): ?array
    {
        $content = (string) $message->content;

        if (preg_match(self::LEAK, $content)) {
            if ($message->role === 'user') {
                return null;
            }
            $content = self::stripLeak($content);
        }

        $tools = $message->role === 'assistant' ? $this->tools((array) $message->steps) : [];
        if ($message->role === 'assistant' && $content === '' && ! $tools) {
            return null;
        }

        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $content,
            'author' => $message->role === 'user' ? ($authors[$message->getAttribute('participant_id')] ?? 'Someone') : 'Agent',
            'at' => $message->getAttribute('created_at')?->toIso8601String(),
            'tools' => $tools,
            'citations' => $message->role === 'assistant' ? $this->citations($content) : [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     * @return list<array{name: string, arguments: array<string, mixed>, status: string, summary: string}>
     */
    private function tools(array $steps): array
    {
        $tools = [];
        foreach ($steps as $step) {
            foreach ((array) ($step['tool_calls'] ?? []) as $call) {
                $result = (string) ($call['result'] ?? '');
                $decoded = json_decode($result, true);
                $failed = is_array($decoded) && array_key_exists('error', $decoded);

                $tools[] = [
                    'name' => (string) ($call['name'] ?? 'tool'),
                    'arguments' => (array) ($call['arguments'] ?? []),
                    'status' => $failed ? 'failed' : 'completed',
                    'summary' => Str::limit($failed ? (string) $decoded['error'] : $result, 300),
                ];
            }
        }

        return array_slice($tools, 0, 60);
    }

    /**
     * File references in the text that exist in the workspace. Anything else is left as plain text.
     *
     * @return list<array{path: string, start: int|null, end: int|null}>
     */
    private function citations(string $content): array
    {
        if (! $this->workspace || ! preg_match_all(self::CITATION, $content, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $found = [];
        foreach ($matches as $m) {
            $path = $m[1];
            $start = ($m[2] ?? '') !== '' ? (int) $m[2] : (($m[4] ?? '') !== '' ? (int) $m[4] : null);
            $end = ($m[3] ?? '') !== '' ? (int) $m[3] : (($m[5] ?? '') !== '' ? (int) $m[5] : null);
            $key = $path.':'.$start.'-'.$end;

            if (! isset($found[$key]) && $this->workspace->has($path)) {
                $found[$key] = ['path' => $path, 'start' => $start, 'end' => $end];
            }
        }

        return array_slice(array_values($found), 0, 12);
    }
}
