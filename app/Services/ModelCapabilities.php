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
        $provider = $provider ?: config('factory.default_provider');
        $model = $model ?: config('factory.default_model');

        if (config("ai.providers.{$provider}.driver") !== 'ollama') {
            return true;
        }

        if (! $model) {
            return false;
        }

        return in_array('tools', $this->ollamaCapabilities($provider, $model), true);
    }

    /** True or false for a local Ollama model, null when the provider does not say. */
    public function supportsVision(?string $provider, ?string $model): ?bool
    {
        $provider = $provider ?: config('factory.default_provider');
        $model = $model ?: config('factory.default_model');

        if (config("ai.providers.{$provider}.driver") !== 'ollama' || ! $model) {
            return null;
        }

        return in_array('vision', $this->ollamaCapabilities($provider, $model), true);
    }

    /** @return list<string> */
    private function ollamaCapabilities(string $provider, string $model): array
    {
        return Cache::remember("factory.caps.{$provider}.{$model}", now()->addMinutes(10), function () use ($provider, $model): array {
            try {
                $response = Http::timeout(3)->post(rtrim((string) config("ai.providers.{$provider}.url"), '/').'/api/show', ['model' => $model]);

                return $response->successful() ? array_values((array) $response->json('capabilities')) : [];
            } catch (\Throwable) {
                return [];
            }
        });
    }
}
