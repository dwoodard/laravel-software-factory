<?php

namespace App\Services\ModelLoading;

use Illuminate\Support\Facades\Cache;

/**
 * Where a model load is right now, for any screen that wants to show it. It lives in the cache, so every request and
 * worker sees the same thing, and it disappears by itself.
 *
 * Shape: status (loading, loaded or failed), percent (null when unknown), started_at (unix seconds), estimate (seconds
 * the last load took, or null), message.
 */
final class LoadState
{
    private function key(string $provider, string $model): string
    {
        return 'factory.load.state.'.$provider.'.'.md5($model);
    }

    private function secondsKey(string $provider, string $model): string
    {
        return 'factory.load.seconds.'.$provider.'.'.md5($model);
    }

    /** @return array{status: string, percent: int|null, started_at: int, estimate: int|null, message: string|null, provider: string, model: string}|null */
    public function get(string $provider, string $model): ?array
    {
        return Cache::get($this->key($provider, $model));
    }

    public function loading(string $provider, string $model, ?int $percent, int $startedAt, ?string $message = null): void
    {
        Cache::put($this->key($provider, $model), [
            'status' => 'loading', 'percent' => $percent, 'started_at' => $startedAt, 'estimate' => $this->typicalSeconds($provider, $model),
            'message' => $message, 'provider' => $provider, 'model' => $model,
        ], now()->addMinutes(20));
    }

    /** A finished load stays visible for a moment, so a screen that polls sees how it ended. */
    public function finished(string $provider, string $model, bool $ok, int $startedAt, ?string $message = null): void
    {
        Cache::put($this->key($provider, $model), [
            'status' => $ok ? 'loaded' : 'failed', 'percent' => $ok ? 100 : null, 'started_at' => $startedAt, 'estimate' => null,
            'message' => $message, 'provider' => $provider, 'model' => $model,
        ], now()->addSeconds(30));
    }

    public function typicalSeconds(string $provider, string $model): ?int
    {
        $seconds = Cache::get($this->secondsKey($provider, $model));

        return is_numeric($seconds) ? (int) $seconds : null;
    }

    /** Remember how long this model took, to estimate the next load. */
    public function rememberSeconds(string $provider, string $model, int $seconds): void
    {
        Cache::put($this->secondsKey($provider, $model), max(1, $seconds), now()->addDays(30));
    }
}
