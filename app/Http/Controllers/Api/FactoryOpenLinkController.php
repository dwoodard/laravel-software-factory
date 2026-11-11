<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Services\LoginLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class FactoryOpenLinkController extends Controller
{
    public function __invoke(Request $request, FactoryInstance $factory, LoginLinks $links): JsonResponse
    {
        Gate::authorize('view', $factory);

        return response()->json(['url' => $links->create($request->user(), $factory), 'expires_in' => LoginLinks::TTL_SECONDS]);
    }
}
