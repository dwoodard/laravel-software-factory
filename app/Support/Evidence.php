<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\ToolCall;
use App\Tools\ToolContext;
use Illuminate\Support\Str;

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
            ->whereIn('tool', ['read_file', 'search_files', 'list_files', 'read_page', ...ToolCall::CLI_READS]);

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
            'searches' => $calls->whereIn('tool', ['search_files', 'cli_grep'])->count(),
            'listings' => $calls->whereIn('tool', ['list_files', 'cli_glob'])->count(),
            'pages_read' => $calls->where('tool', 'read_page')->count(),
        ];
    }

    /**
     * What an agent did in the turn it is in before it messaged the team, in a line or two for whoever reads the message:
     * each tool with how often it was called, and the files it read. The reader can then tell a checked answer from a guess.
     */
    public static function work(Conversation $conversation): string
    {
        $since = Conversation::query()->whereKey($conversation->id)->value('updated_at') ?? now();
        $calls = ToolCall::query()->where('conversation_id', $conversation->id)->where('created_at', '>=', $since)->whereNotIn('tool', ['team_send', 'team_read'])->orderBy('id')->limit(200)->get(['tool', 'status', 'input']);
        if ($calls->isEmpty()) {
            return 'No tool calls before this message, so anything it says about the project is unchecked.';
        }

        $tools = $calls->groupBy('tool')->map(function ($group, $tool) {
            $failed = $group->where('status', 'failed')->count();

            return "{$tool} {$group->count()}".($failed ? " ({$failed} failed)" : '');
        })->implode(', ');

        $done = $calls->where('status', 'completed');
        // A path is text the member wrote, so it is cut down to what a path needs before anyone reads it.
        $files = array_map(fn (string $path): string => Str::limit((string) preg_replace('/[^\w\-.\/ ]/', '', $path), 120), self::files($done));
        $read = match (true) {
            $files !== [] => 'Files read: '.implode(', ', array_slice($files, 0, 10)).(count($files) > 10 ? ', and '.(count($files) - 10).' more' : ''),
            $done->whereIn('tool', ['search_files', 'read_page', 'cli_grep'])->isNotEmpty() => null,
            default => 'It read no files or pages.',
        };

        return "Tool calls before this message, from the record: {$tools}.".($read ? " {$read}" : '');
    }

    /**
     * The paths the read_file calls among these asked for, and those a CLI agent read itself, each once, whether one at a
     * time or as a batch.
     *
     * @param  iterable<ToolCall>  $calls
     * @return list<string>
     */
    public static function files(iterable $calls): array
    {
        $files = [];
        foreach ($calls as $call) {
            $input = in_array($call->tool, ['read_file', 'cli_read'], true) ? ($call->input ?? []) : [];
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
