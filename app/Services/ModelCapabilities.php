<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * What a model can do. Local Ollama models differ (some cannot call tools), so they are asked.
 * Hosted providers are assumed to support tools. An unreachable server counts as unsupported, so a chat
 * still works instead of failing on a tools request.
 */
class ModelCapabilities
{
    public function supportsTools(?string $provider, ?string $model): bool
    {
        $provider = $provider ?: config('lsf.default_provider');
        $model = $model ?: config('lsf.default_model');

        if (config("ai.providers.{$provider}.driver") !== 'ollama') {
            return true;
        }

        if (! $model) {
            return false;
        }

        return Cache::remember("lsf.tools.{$provider}.{$model}", now()->addMinutes(10), function () use ($provider, $model): bool {
            try {
                $response = Http::timeout(3)->post(rtrim((string) config("ai.providers.{$provider}.url"), '/').'/api/show', ['model' => $model]);

                return $response->successful() && in_array('tools', (array) $response->json('capabilities'), true);
            } catch (\Throwable) {
                return false;
            }
        });
    }
}
