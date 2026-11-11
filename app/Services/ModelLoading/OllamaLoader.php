<?php

namespace App\Services\ModelLoading;

use App\Contracts\ModelLoader;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Ollama loads a model with one call that returns when it is ready. It reports no progress while it works and lists
 * the model as running only once it is fully loaded. So there is no percent to read. The coordinator measures how long
 * each load takes, and screens use that to show an estimate.
 */
final class OllamaLoader implements ModelLoader
{
    public function handles(string $provider): bool
    {
        return config("ai.providers.{$provider}.driver") === 'ollama';
    }

    public function isLoaded(string $provider, string $model): ?bool
    {
        try {
            $running = Http::timeout(3)->get($this->base($provider).'/api/ps');

            if (! $running->successful()) {
                return null;
            }
            foreach ((array) ($running->json('models') ?? []) as $m) {
                if (is_array($m) && (($m['name'] ?? null) === $model || ($m['model'] ?? null) === $model)) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable) {
            return null;
        }
    }

    public function load(string $provider, string $model, int $contextWindow, callable $report): void
    {
        $report(new LoadProgress);

        // No prompt: Ollama loads the model and stops. It is then kept for a while so the next turn does not wait again.
        $response = Http::timeout(600)->post($this->base($provider).'/api/generate', ['model' => $model, 'keep_alive' => (string) config('factory.model_loading.keep_alive'), 'stream' => false]);

        if (! $response->successful() || $response->json('error')) {
            throw new RuntimeException('Ollama could not load the model: '.($response->json('error') ?: 'HTTP '.$response->status()));
        }

        $report(new LoadProgress(100));
    }

    private function base(string $provider): string
    {
        return rtrim((string) config("ai.providers.{$provider}.url"), '/');
    }
}
