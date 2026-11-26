<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Workspaces\WorkingCopy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * What agents changed in a factory's own working copy outside a run, for a person who wants it in their checkout
 * (`factory pull copy`). Members read it. Reading never makes a copy and never changes the person's checkout.
 */
class FactoryCopyController extends Controller
{
    public function show(FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);

        return response()->json(['data' => WorkingCopy::for($factory)->changes()]);
    }

    public function patch(FactoryInstance $factory): Response
    {
        Gate::authorize('view', $factory);
        $patch = WorkingCopy::for($factory)->changesPatch();
        abort_if($patch === '', 404, 'Nothing has changed in this factory\'s copy.');

        return response($patch, 200, ['Content-Type' => 'text/x-patch; charset=utf-8']);
    }
}
