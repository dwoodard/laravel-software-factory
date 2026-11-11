<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function index(Request $request): JsonResource
    {
        return ProjectResource::collection(
            Project::query()->visibleTo($request->user())->when($request->query('uuid'), fn ($q, $uuid) => $q->where('uuid', $uuid))->paginate()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());

        $project = Project::query()->create($data);
        $project->members()->attach($request->user()->id, ['role' => 'owner']);

        return (new ProjectResource($project->refresh()))->response()->setStatusCode(201);
    }

    public function show(Project $project): JsonResource
    {
        Gate::authorize('view', $project);

        return new ProjectResource($project);
    }

    public function update(Request $request, Project $project): JsonResource
    {
        Gate::authorize('update', $project);
        $data = $request->validate($this->rules($project));
        $project->update($data);

        return new ProjectResource($project);
    }

    public function destroy(Project $project): JsonResponse
    {
        Gate::authorize('delete', $project);
        $project->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, string|list<mixed>> */
    private function rules(?Project $current = null): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'max:255', Rule::unique('factory_projects', 'slug')->ignore($current)],
            'repository_url' => 'nullable|url',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }
}
