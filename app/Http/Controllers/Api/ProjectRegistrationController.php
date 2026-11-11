<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Idempotent project registration used by the factory CLI.
 * Match order: uuid, then repository_url, otherwise create.
 */
class ProjectRegistrationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'uuid' => ['nullable', 'uuid'],
            'repository_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $project = null;

        if (! empty($data['uuid'])) {
            $project = Project::query()->visibleTo($request->user())->where('uuid', $data['uuid'])->first();
        }

        if (! $project && ! empty($data['repository_url'])) {
            $project = Project::query()->visibleTo($request->user())->where('repository_url', $data['repository_url'])->first();
        }

        $created = ! $project;

        $project ??= Project::query()->create([
            'name' => $data['name'],
            'repository_url' => $data['repository_url'] ?? null,
            'slug' => $this->uniqueSlug($data['name']),
        ]);

        if ($created) {
            $project->members()->attach($request->user()->id, ['role' => 'owner']);
        }

        return (new ProjectResource($project->refresh()))->response()->setStatusCode($created ? 201 : 200);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'project';
        $slug = $base;

        for ($i = 2; Project::query()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
