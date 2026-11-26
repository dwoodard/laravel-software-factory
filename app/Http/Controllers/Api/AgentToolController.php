<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ToolDefinitionResource;
use App\Models\Agent;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/** Replaces the set of tools an agent may use. */
class AgentToolController extends Controller
{
    public function __invoke(Request $request, Agent $agent): AnonymousResourceCollection
    {
        Gate::authorize('update', $agent);
        $data = $request->validate([
            'tools' => ['present', 'array'],
            'tools.*.id' => ['required', 'integer', 'exists:factory_tools,id'],
            'tools.*.enabled' => ['sometimes', 'boolean'],
        ]);

        $tools = [];
        foreach ($data['tools'] as $tool) {
            $tools[(int) $tool['id']] = (bool) ($tool['enabled'] ?? true);
        }
        FactoryOperations::for($agent->factoryInstance)->agentToolsSet(Actor::human($request->user()), $agent, $tools, $request->input('reason'));

        return ToolDefinitionResource::collection($agent->tools()->get());
    }
}
