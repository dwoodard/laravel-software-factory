<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A factory's stage through the API, for the CLI: go live, retire, restore. Only its project's owner. */
class LifecycleController extends Controller
{
    public function __invoke(Request $request, FactoryInstance $factory, string $action): JsonResponse
    {
        Gate::authorize('update', $factory);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        $ops = FactoryOperations::for($factory);
        $actor = Actor::human($request->user());

        try {
            match ($action) {
                'go-live' => $ops->goLive($actor, $reason),
                'retire' => $ops->retire($actor, $reason),
                'restore' => $ops->restore($actor, $reason),
                default => abort(404),
            };
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], match ($e->reason) {
                'not_found' => 404, 'denied' => 403, default => 422
            });
        }
        $factory->refresh();

        return response()->json(['data' => ['id' => $factory->id, 'name' => $factory->name, 'status' => $factory->status, 'stage' => $factory->isRetired() ? 'retired' : $factory->stage()]]);
    }
}
