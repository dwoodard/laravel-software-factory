<?php

namespace App\Contracts;

use App\Services\ModelLoading\LoadProgress;

/**
 * How one kind of provider brings a model into memory. A local provider such as LM Studio or Ollama loads a model the
 * first time it is asked for, and the person waits with nothing to look at. A loader lets Laravel Software Factory do that load itself and
 * report how far it got. A provider with nothing to load (a hosted one) simply has no loader.
 *
 * Implementations run a fixed action for a model name that was checked against the provider's own list. They never
 * run text that came from a model or a person.
 */
interface ModelLoader
{
    /** Whether this loader is for the provider, by the name it has in config/ai.php. */
    public function handles(string $provider): bool;

    /** True when the model is in memory now, false when it is not, null when that cannot be told. */
    public function isLoaded(string $provider, string $model): ?bool;

    /**
     * Bring the model into memory and wait until it is ready. Call $report as progress is made, with a percent only
     * when the provider really reports one. Throw when it cannot be loaded.
     *
     * @param  callable(LoadProgress): void  $report
     */
    public function load(string $provider, string $model, int $contextWindow, callable $report): void;
}
