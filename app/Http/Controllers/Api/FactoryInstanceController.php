<?php

namespace App\Http\Controllers\Api;

use App\Enums\FactoryLifecycle;
use App\Enums\FactoryStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\FactoryInstanceResource;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Support\AgentPresets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class FactoryInstanceController extends Controller
{
    public function index(Project $project): JsonResource
    {
        Gate::authorize('view', $project);

        return FactoryInstanceResource::collection($project->factories()->paginate());
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);
        $data = $request->validate(
            $this->rules($project) + ['preset' => ['sometimes', 'nullable', Rule::in(array_keys(AgentPresets::all()))]],
            $this->messages($request),
        );
        $preset = $data['preset'] ?? null;
        unset($data['preset']);

        if ($preset) {
            $p = AgentPresets::get($preset);
            $data += ['mission' => $p['mission'], 'lifecycle' => $p['lifecycle'], 'settings' => ['preset' => $preset]];
        }

        $factory = $project->factories()->create($data);
        $factory->createDefaultAgent($preset);

        return (new FactoryInstanceResource($factory->refresh()))->response()->setStatusCode(201);
    }

    public function show(FactoryInstance $factory): JsonResource
    {
        Gate::authorize('view', $factory);

        return new FactoryInstanceResource($factory);
    }

    public function update(Request $request, FactoryInstance $factory): JsonResource
    {
        Gate::authorize('update', $factory);
        $data = $request->validate($this->rules($factory->project, $factory), $this->messages($request));
        $factory->update($data);

        return new FactoryInstanceResource($factory);
    }

    public function destroy(FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('delete', $factory);
        $factory->delete();

        return response()->json(null, 204);
    }

    /**
     * A slug names one factory in its project, so a second one is refused here with a message a person can act on.
     *
     * @return array<string, string|list<mixed>>
     */
    private function rules(Project $project, ?FactoryInstance $current = null): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'max:255', Rule::unique('factory_instances', 'slug')->where('project_id', $project->id)->ignore($current)],
            'mission' => 'nullable|string',
            'lifecycle' => 'sometimes|in:'.implode(',', array_column(FactoryLifecycle::cases(), 'value')),
            'status' => 'sometimes|in:'.implode(',', array_column(FactoryStatus::cases(), 'value')),
            'settings' => 'nullable|array',
        ];

        return $current ? $this->forUpdate($rules) : $rules;
    }

    /** @return array<string, string> */
    private function messages(Request $request): array
    {
        $slug = $request->string('slug');

        return ['slug.unique' => "This project already has a factory called \"{$slug}\". Use it with: factory use {$slug}"];
    }
}
