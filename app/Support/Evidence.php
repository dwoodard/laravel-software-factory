<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\ToolCall;
use App\Tools\ToolContext;

/**
 * What an agent looked at in the turn it is in, taken from the record of its tool calls and never from what it says. It
 * is saved with a page the agent writes, so a reader can tell a report that rests on the project's files from one that
 * rests on nothing.
 */
final class Evidence
{
    /** @return array{files: list<string>, files_read: int, searches: int, listings: int, pages_read: int} */
    public static function for(ToolContext $context): array
    {
        $calls = ToolCall::query()->where('factory_id', $context->factory->id)->where('agent_id', $context->agent->id)->where('status', 'completed')
            ->whereIn('tool', ['read_file', 'search_files', 'list_files', 'read_page']);

        // One turn: a subagent run, a work item step, or the answer a conversation is waiting for now.
        match (true) {
            $context->subagentRun !== null => $calls->where('subagent_run_id', $context->subagentRun->id),
            $context->stepRun !== null => $calls->where('step_run_id', $context->stepRun->id),
            $context->conversation !== null => $calls->where('conversation_id', $context->conversation->id)->where('created_at', '>=', Conversation::query()->whereKey($context->conversation->id)->value('updated_at') ?? now()),
            default => $calls->whereRaw('1 = 0'),
        };
        $calls = $calls->orderBy('id')->limit(200)->get(['tool', 'input']);

        $files = self::files($calls);

        return [
            'files' => array_slice($files, 0, 20),
            'files_read' => count($files),
            'searches' => $calls->where('tool', 'search_files')->count(),
            'listings' => $calls->where('tool', 'list_files')->count(),
            'pages_read' => $calls->where('tool', 'read_page')->count(),
        ];
    }

    /**
     * The paths the read_file calls among these asked for, each once, whether one at a time or as a batch.
     *
     * @param  iterable<ToolCall>  $calls
     * @return list<string>
     */
    public static function files(iterable $calls): array
    {
        $files = [];
        foreach ($calls as $call) {
            $input = $call->tool === 'read_file' ? ($call->input ?? []) : [];
            foreach ([$input, ...array_filter((array) ($input['files'] ?? []), 'is_array')] as $file) {
                $path = $file['path'] ?? null;
                is_string($path) && $path !== '' && $files[$path] = true;
            }
        }

        return array_keys($files);
    }

    /**
     * One line a person or an agent can read.
     *
     * @param  array<string, mixed>|null  $evidence
     */
    public static function summary(?array $evidence): ?string
    {
        if ($evidence === null) {
            return null;
        }

        $parts = array_filter([
            ($n = (int) ($evidence['files_read'] ?? 0)) ? $n.' file'.($n === 1 ? '' : 's').' read' : null,
            ($n = (int) ($evidence['searches'] ?? 0)) ? $n.' search'.($n === 1 ? '' : 'es') : null,
            ($n = (int) ($evidence['pages_read'] ?? 0)) ? $n.' page'.($n === 1 ? '' : 's').' read' : null,
        ]);

        if ($parts) {
            return 'Based on '.implode(', ', $parts);
        }

        return (int) ($evidence['listings'] ?? 0) > 0 ? 'Unchecked: the agent listed folders but read no files' : 'Unchecked: the agent read no files or pages before writing this';
    }
}
