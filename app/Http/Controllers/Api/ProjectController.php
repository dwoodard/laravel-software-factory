<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function index(Request $request): JsonResource
    {
        return ProjectResource::collection(
            Project::query()->when($request->query('uuid'), fn ($q, $uuid) => $q->where('uuid', $uuid))->paginate()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());

        return (new ProjectResource(Project::query()->create($data)->refresh()))->response()->setStatusCode(201);
    }

    public function show(Project $project): JsonResource
    {
        return new ProjectResource($project);
    }

    public function update(Request $request, Project $project): JsonResource
    {
        $data = $request->validate($this->rules($project));
        $project->update($data);

        return new ProjectResource($project);
    }

    public function destroy(Project $project): JsonResponse
    {
        $project->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?Project $current = null): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'max:255', Rule::unique('lsf_projects', 'slug')->ignore($current)],
            'repository_url' => 'nullable|url',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
