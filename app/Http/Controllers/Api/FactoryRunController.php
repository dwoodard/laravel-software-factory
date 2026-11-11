<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\WorkflowRunResource;
use App\Models\FactoryInstance;
use App\Models\WorkflowRun;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/** Every run in a factory, newest first. */
class FactoryRunController extends Controller
{
    public function __invoke(FactoryInstance $factory): AnonymousResourceCollection
    {
        Gate::authorize('view', $factory);

        return WorkflowRunResource::collection(
            WorkflowRun::query()->whereHas('workItem', fn ($q) => $q->where('factory_id', $factory->id))
                ->with(['workItem:id,title', 'agent'])->orderByDesc('id')->paginate(25)
        );
    }
}
