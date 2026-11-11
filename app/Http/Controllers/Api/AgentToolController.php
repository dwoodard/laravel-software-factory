<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ToolDefinitionResource;
use App\Models\Agent;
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

        $sync = [];
        foreach ($data['tools'] as $tool) {
            $sync[$tool['id']] = ['enabled' => $tool['enabled'] ?? true];
        }

        $agent->tools()->sync($sync);

        return ToolDefinitionResource::collection($agent->tools()->get());
    }
}
