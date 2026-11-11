<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AgentResource;
use App\Models\Agent;
use App\Models\FactoryInstance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class AgentController extends Controller
{
    public function index(FactoryInstance $factory): JsonResource
    {
        Gate::authorize('view', $factory);

        return AgentResource::collection($factory->agents()->paginate());
    }

    public function store(Request $request, FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate($this->rules());

        return (new AgentResource($factory->agents()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(Agent $agent): JsonResource
    {
        Gate::authorize('view', $agent);

        return new AgentResource($agent);
    }

    public function update(Request $request, Agent $agent): JsonResource
    {
        Gate::authorize('update', $agent);
        $data = $request->validate($this->rules($agent));
        $agent->update($data);

        return new AgentResource($agent);
    }

    public function destroy(Agent $agent): JsonResponse
    {
        Gate::authorize('delete', $agent);
        $agent->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?Agent $current = null): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'runtime' => 'required|in:laravel-ai,codex-cli,claude-cli,pi-durable',
            'provider' => 'nullable|string|max:64',
            'model' => 'nullable|string',
            'reasoning' => 'nullable|in:low,medium,high',
            'context' => 'nullable|array',
            'instructions' => 'nullable|string',
            'settings' => 'nullable|array',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
