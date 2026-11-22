<?php

namespace App\Services;

use App\Models\FactoryInstance;
use Illuminate\Support\Facades\DB;

/**
 * Token use by provider and model, from the usage stored on each assistant message. A reply records its own provider
 * and model. Older replies did not, so they are counted under the agent's current ones, which may differ.
 */
final class UsageReport
{
    /** @return list<array{provider: string, model: string, turns: int, input: int, cached: int, output: int}> */
    public static function for(FactoryInstance $factory, int $days): array
    {
        $rows = DB::table('agent_conversation_messages as m')
            ->join('factory_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->join('factory_agents as a', 'a.id', '=', 'c.agent_id')
            ->where('c.factory_id', $factory->id)->where('m.role', 'assistant')->where('m.created_at', '>=', now()->subDays($days))
            ->get(['m.usage', 'm.meta', 'a.provider', 'a.runtime', 'a.model']);

        $totals = [];
        foreach ($rows as $row) {
            $usage = (array) json_decode((string) $row->usage, true);
            $meta = (array) json_decode((string) $row->meta, true);
            $provider = (string) ($meta['provider'] ?? ($row->runtime === 'laravel-ai' ? $row->provider : $row->runtime) ?? 'unknown');
            $model = (string) ($meta['model'] ?? $row->model ?? 'default');

            $key = "{$provider}|{$model}";
            $totals[$key] ??= ['provider' => $provider, 'model' => $model, 'turns' => 0, 'input' => 0, 'cached' => 0, 'output' => 0];
            $totals[$key]['turns']++;
            $totals[$key]['input'] += (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0);
            $totals[$key]['cached'] += (int) ($usage['cache_read_input_tokens'] ?? $usage['cached_input_tokens'] ?? 0);
            $totals[$key]['output'] += (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0);
        }

        usort($totals, fn ($a, $b) => $b['input'] + $b['output'] <=> $a['input'] + $a['output']);

        return $totals;
    }
}
