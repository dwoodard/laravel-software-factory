<?php

namespace App\Services\ModelLoading;

use App\Contracts\ModelLoader;
use App\Services\ModelCatalog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes sure a model is in memory before it is used, through the loader for its provider, and keeps the progress in
 * LoadState. If a model cannot be loaded here, nothing is lost: the provider still loads it on first use, as it always did.
 */
final class ModelLoaders
{
    /** @var iterable<ModelLoader> */
    private readonly iterable $loaders;

    /**
     * Without loaders given, it uses the ones the platform ships, so nothing has to be registered for it to work. The
     * `factory.model-loaders` tag in AppServiceProvider supplies the list when one is registered.
     *
     * @param  iterable<ModelLoader>|null  $loaders
     */
    public function __construct(?iterable $loaders, private readonly LoadState $state, private readonly ModelCatalog $catalog)
    {
        $this->loaders = $loaders ?? [new LmStudioLoader, new OllamaLoader];
    }

    public function for(string $provider): ?ModelLoader
    {
        foreach ($this->loaders as $loader) {
            if ($loader->handles($provider)) {
                return $loader;
            }
        }

        return null;
    }

    /** A model name that is safe to hand to a command: a plain id, never an option. */
    public static function safe(string $model): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/@+\-]{0,199}$/', $model) === 1;
    }

    /**
     * Ready, or not something that can be told. Only a clear "not loaded" is worth loading for. The answer changes over
     * time, because another worker may finish loading it while this one waits.
     *
     * @phpstan-impure
     */
    private function ready(ModelLoader $loader, string $provider, string $model): bool
    {
        return $loader->isLoaded($provider, $model) !== false;
    }

    /** @return bool true when the model is ready or there is nothing to do, false when a load was tried and failed */
    public function ensureLoaded(string $provider, ?string $model): bool
    {
        if (! config('factory.model_loading.enabled') || ! $model || ! self::safe($model) || ! ($loader = $this->for($provider))) {
            return true;
        }

        if ($this->ready($loader, $provider, $model) || ! $this->catalog->has($provider, $model)) {
            return true;
        }

        // One load at a time per model. A second turn waits for the first, and then finds it loaded.
        $lock = Cache::lock('factory.load.lock.'.$provider.'.'.md5($model), 900);
        try {
            $lock->block(600);
        } catch (LockTimeoutException) {
            return true;
        }

        $started = time();
        try {
            if ($this->ready($loader, $provider, $model)) {
                return true;
            }

            $this->state->loading($provider, $model, null, $started);
            $last = null;
            $loader->load($provider, $model, (int) config('factory.default_context_window'), function (LoadProgress $progress) use ($provider, $model, $started, &$last): void {
                if ($progress->percent !== $last) {
                    $last = $progress->percent;
                    $this->state->loading($provider, $model, $progress->percent, $started, $progress->message);
                }
            });

            $this->state->rememberSeconds($provider, $model, time() - $started);
            $this->state->finished($provider, $model, true, $started);

            return true;
        } catch (Throwable $e) {
            Log::warning("Could not load {$provider} {$model}: ".$e->getMessage());
            $this->state->finished($provider, $model, false, $started, $e->getMessage());

            return false;
        } finally {
            $lock->release();
        }
    }
}
