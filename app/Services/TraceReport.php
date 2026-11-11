<?php

namespace App\Services;

use App\Models\FactoryInstance;
use Illuminate\Support\Facades\DB;

/**
 * The agent's recent turns, newest first: which provider and model answered, how many tokens it used, and every tool
 * it called on the way with its status, how long it took and any error. A tool call belongs to the first reply that
 * was stored at or after it, in the same conversation. Tool input and output are left out on purpose.
 */
final class TraceReport
{
    /** @return list<array<string, mixed>> */
    public static function for(FactoryInstance $factory, int $limit = 30): array
    {
        $replies = DB::table('agent_conversation_messages as m')
            ->join('factory_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->join('factory_agents as a', 'a.id', '=', 'c.agent_id')
            ->where('c.factory_id', $factory->id)->where('m.role', 'assistant')
            ->orderByDesc('m.created_at')->orderByDesc('m.id')->limit($limit)
            ->get(['m.id', 'm.conversation_id', 'm.created_at', 'm.usage', 'm.meta', 'c.title', 'a.provider', 'a.runtime', 'a.model']);

        $calls = DB::table('factory_tool_calls')->where('factory_id', $factory->id)->whereIn('conversation_id', $replies->pluck('conversation_id')->unique())
            ->where('created_at', '>=', $replies->min('created_at') ? now()->parse($replies->min('created_at'))->subMinutes(30) : now())
            ->orderBy('id')->get(['conversation_id', 'tool', 'status', 'duration_ms', 'error', 'subagent_run_id', 'created_at']);

        $turns = [];
        foreach ($replies->sortBy([['created_at', 'asc'], ['id', 'asc']]) as $reply) {
            $usage = (array) json_decode((string) $reply->usage, true);
            $meta = (array) json_decode((string) $reply->meta, true);
            $turns[$reply->id] = [
                'id' => $reply->id,
                'at' => now()->parse($reply->created_at)->toIso8601String(),
                'conversation' => (string) $reply->title,
                'provider' => (string) ($meta['provider'] ?? ($reply->runtime === 'laravel-ai' ? $reply->provider : $reply->runtime) ?? 'unknown'),
                'model' => (string) ($meta['model'] ?? $reply->model ?? 'default'),
                'input' => (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0),
                'output' => (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0),
                'tools' => [],
                '_c' => $reply->conversation_id,
                '_t' => $reply->created_at,
            ];
        }

        // Each call goes to the first reply in its conversation that is not older than the call.
        foreach ($calls as $call) {
            foreach ($turns as &$turn) {
                if ($turn['_c'] === $call->conversation_id && $turn['_t'] >= $call->created_at) {
                    $turn['tools'][] = [
                        'tool' => $call->tool, 'status' => $call->status, 'ms' => $call->duration_ms, 'subagent' => $call->subagent_run_id !== null,
                        'error' => $call->error ? mb_substr((string) $call->error, 0, 200) : null,
                    ];
                    break;
                }
            }
            unset($turn);
        }

        return array_values(array_reverse(array_map(fn ($t) => array_diff_key($t, ['_c' => 1, '_t' => 1]), $turns)));
    }
}
