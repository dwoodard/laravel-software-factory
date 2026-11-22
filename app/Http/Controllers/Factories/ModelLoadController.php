<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Jobs\LoadModel;
use App\Models\FactoryInstance;
use App\Services\ModelCatalog;
use App\Services\ModelLoading\LoadState;
use App\Services\ModelLoading\ModelLoaders;
use App\Support\SelectedAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Where a local model's load has got to, and a way to start one. */
class ModelLoadController extends Controller
{
    /** The load for a model: the agent's own when none is named. null when nothing is loading. */
    public function show(Request $request, FactoryInstance $factory, LoadState $state): JsonResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['provider' => ['sometimes', 'string', 'max:64'], 'model' => ['sometimes', 'string', 'max:200']]);
        $agent = SelectedAgent::for($request, $factory);
        $provider = $data['provider'] ?? ($agent?->provider ?: (string) config('factory.default_provider'));
        $model = $data['model'] ?? ($agent?->model ?: config('factory.default_model'));

        // `now` is the server's clock, so a timer in the browser does not drift from `started_at`.
        return response()->json(['load' => $model ? $state->get($provider, (string) $model) : null, 'now' => time()]);
    }

    public function store(Request $request, FactoryInstance $factory, ModelLoaders $loaders, ModelCatalog $catalog): JsonResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['provider' => ['required', 'string', 'max:64'], 'model' => ['required', 'string', 'max:200']]);

        // Only a model the provider itself lists, on a provider that has a loader. Nothing else is ever run.
        if (! $loaders->for($data['provider']) || ! ModelLoaders::safe($data['model']) || ! $catalog->has($data['provider'], $data['model'])) {
            return response()->json(['message' => 'That model cannot be loaded from here.'], 422);
        }

        LoadModel::dispatch($data['provider'], $data['model']);

        return response()->json(['queued' => true], 202);
    }
}
