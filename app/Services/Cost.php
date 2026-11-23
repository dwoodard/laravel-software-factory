<?php

namespace App\Services;

use App\Models\FactoryInstance;
use Illuminate\Support\Facades\DB;

/**
 * What a factory's answers cost today, per agent. Tokens come from what each provider reported with its reply.
 * A local model costs nothing. A hosted model is priced from config('factory.prices'). One with no price there is
 * not guessed at: its tokens are reported as unpriced, so a total never looks smaller than it is.
 */
final class Cost
{
    /** @return array{total: float, tokens: int, unpriced_tokens: int, agents: array<int, array{cost: float, tokens: int, unpriced_tokens: int}>} */
    public static function today(FactoryInstance $factory): array
    {
        $rows = DB::table('agent_conversation_messages as m')
            ->join('factory_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->leftJoin('factory_agents as a', 'a.id', '=', 'c.agent_id')
            ->where('c.factory_id', $factory->id)->where('m.role', 'assistant')->where('m.created_at', '>=', now()->startOfDay())
            ->get(['c.agent_id', 'm.usage', 'm.meta', 'a.provider', 'a.runtime', 'a.model']);

        $catalog = app(ModelCatalog::class);
        $out = ['total' => 0.0, 'tokens' => 0, 'unpriced_tokens' => 0, 'agents' => []];

        foreach ($rows as $row) {
            $usage = (array) json_decode((string) $row->usage, true);
            $meta = (array) json_decode((string) $row->meta, true);
            $provider = (string) ($meta['provider'] ?? ($row->runtime === 'laravel-ai' ? ($row->provider ?: config('factory.default_provider')) : $row->runtime));
            $model = (string) ($meta['model'] ?? $row->model ?? config('factory.default_model'));
            $input = (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0);
            $output = (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0);

            $price = self::price($catalog, $provider, $model);
            $cost = $price === null ? 0.0 : ($input * $price[0] + $output * $price[1]) / 1_000_000;
            $unpriced = $price === null ? $input + $output : 0;

            $agent = (int) $row->agent_id;
            $mine = $out['agents'][$agent] ?? ['cost' => 0.0, 'tokens' => 0, 'unpriced_tokens' => 0];
            $out['agents'][$agent] = ['cost' => $mine['cost'] + $cost, 'tokens' => $mine['tokens'] + $input + $output, 'unpriced_tokens' => $mine['unpriced_tokens'] + $unpriced];
            $out['total'] += $cost;
            $out['tokens'] += $input + $output;
            $out['unpriced_tokens'] += $unpriced;
        }

        return $out;
    }

    /**
     * Dollars per million tokens as [input, output]: zero for a local model, the configured price for a hosted one,
     * or null when nobody has said what it costs.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function price(ModelCatalog $catalog, string $provider, string $model): ?array
    {
        if ($catalog->isLocal($provider)) {
            return [0.0, 0.0];
        }

        $price = config("factory.prices.{$provider}/{$model}") ?? config("factory.prices.{$model}");

        return is_array($price) && count($price) === 2 ? [(float) $price[0], (float) $price[1]] : null;
    }
}
