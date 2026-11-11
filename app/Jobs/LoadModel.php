<?php

namespace App\Jobs;

use App\Services\ModelLoading\ModelLoaders;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Loads a local model into memory ahead of use, so the first message does not wait. Progress is read from LoadState. */
class LoadModel implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $provider, public string $model) {}

    public function handle(ModelLoaders $loaders): void
    {
        $loaders->ensureLoaded($this->provider, $this->model);
    }
}
