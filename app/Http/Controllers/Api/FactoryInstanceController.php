<?php

namespace App\Http\Controllers\Api;

use App\Enums\FactoryLifecycle;
use App\Enums\FactoryStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\FactoryInstanceResource;
use App\Models\FactoryInstance;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FactoryInstanceController extends Controller
{
    public function index(Project $project): JsonResource
    {
        return FactoryInstanceResource::collection($project->factories()->paginate());
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate($this->rules());

        return (new FactoryInstanceResource($project->factories()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(FactoryInstance $factory): JsonResource
    {
        return new FactoryInstanceResource($factory);
    }

    public function update(Request $request, FactoryInstance $factory): JsonResource
    {
        $data = $request->validate($this->rules($factory));
        $factory->update($data);

        return new FactoryInstanceResource($factory);
    }

    public function destroy(FactoryInstance $factory): JsonResponse
    {
        $factory->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?FactoryInstance $current = null): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'slug' => 'required|string|max:255',
            'mission' => 'nullable|string',
            'lifecycle' => 'sometimes|in:'.implode(',', array_column(FactoryLifecycle::cases(), 'value')),
            'status' => 'sometimes|in:'.implode(',', array_column(FactoryStatus::cases(), 'value')),
            'settings' => 'nullable|array',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
