<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ToolDefinitionResource;
use App\Models\ToolDefinition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class ToolDefinitionController extends Controller
{
    public function index(): JsonResource
    {
        return ToolDefinitionResource::collection(ToolDefinition::query()->paginate());
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', ToolDefinition::class);
        $data = $request->validate($this->rules());

        return (new ToolDefinitionResource(ToolDefinition::query()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(ToolDefinition $tool): JsonResource
    {
        Gate::authorize('view', $tool);

        return new ToolDefinitionResource($tool);
    }

    public function update(Request $request, ToolDefinition $tool): JsonResource
    {
        Gate::authorize('update', $tool);
        $data = $request->validate($this->rules($tool));
        $tool->update($data);

        return new ToolDefinitionResource($tool);
    }

    public function destroy(ToolDefinition $tool): JsonResponse
    {
        Gate::authorize('delete', $tool);
        $tool->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?ToolDefinition $current = null): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'version' => 'required|string|max:64',
            'contract' => 'nullable|array',
            'approved' => 'sometimes|boolean',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
