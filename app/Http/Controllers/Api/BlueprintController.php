<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The server's blueprints through the API, for the CLI. Anyone who can see the meta-factory reads them; only its project's
 * owner activates or retires a version, or upgrades a factory, which they must own too.
 */
class BlueprintController extends Controller
{
    public function index(): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('view', $meta);

        return response()->json(['data' => ['blueprints' => MetaFactory::blueprintsView(), 'factories' => MetaFactory::for($meta)->factoryList()]]);
    }

    public function activate(Request $request, string $key, int $version): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => ['blueprint' => MetaFactory::for($meta)->blueprintActivate(Actor::human($request->user()), $key, $version, $reason)->ref(), 'status' => 'active']);
    }

    public function retire(Request $request, string $key, int $version): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => ['blueprint' => MetaFactory::for($meta)->blueprintRetire(Actor::human($request->user()), $key, $version, $reason)->ref(), 'status' => 'retired']);
    }

    public function upgrade(Request $request, FactoryInstance $factory): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        Gate::authorize('update', $factory);
        $version = $request->validate(['version' => ['nullable', 'integer', 'min:1']])['version'] ?? null;

        return $this->act(fn () => MetaFactory::for($meta)->upgrade(Actor::human($request->user()), MetaFactory::for($meta)->factoryFind($factory->id), $version !== null ? (int) $version : null));
    }

    private function meta(): FactoryInstance
    {
        return MetaFactory::find() ?? abort(404, 'This server has no meta-factory. Start one from the Meta-factory template.');
    }

    /** @param  Closure(): array<string, mixed>  $operation */
    private function act(Closure $operation): JsonResponse
    {
        try {
            return response()->json(['data' => $operation()]);
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], match ($e->reason) {
                'not_found' => 404, 'denied' => 403, default => 422
            });
        }
    }
}
