<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
            'local_path' => ['nullable', 'string', 'max:500'],
        ]);

        $project = null;

        if (! empty($data['uuid'])) {
            $project = Project::query()->visibleTo($request->user())->where('uuid', $data['uuid'])->first();
        }

        if (! $project && ! empty($data['repository_url'])) {
            $project = Project::query()->visibleTo($request->user())->where('repository_url', $data['repository_url'])->first();
        }

        $created = ! $project;

        // The folder the project is in on this machine. Only an administrator may give one: cloning a path lets whoever names it
        // read that repository, so for everyone else it is ignored and the project keeps its repository URL as its source.
        $path = $request->user()->isFactoryAdmin() ? $this->checkoutPath($data['local_path'] ?? null) : null;

        $project ??= Project::query()->create([
            'name' => $data['name'],
            'repository_url' => $data['repository_url'] ?? null,
            'local_path' => $path,
            'slug' => $this->uniqueSlug($data['name']),
        ]);

        if (! $created && $path && $project->local_path !== $path) {
            $project->update(['local_path' => $path]);
        }

        if ($created) {
            $project->members()->attach($request->user()->id, ['role' => 'owner']);
        }

        return (new ProjectResource($project->refresh()))->response()->setStatusCode($created ? 201 : 200);
    }

    /** An absolute path to a git checkout, or an error the CLI can show. */
    private function checkoutPath(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $real = str_starts_with($path, '/') ? realpath($path) : false;
        if ($real === false || ! is_dir($real.'/.git')) {
            throw ValidationException::withMessages(['local_path' => 'The folder must be an absolute path to a git checkout on the server.']);
        }

        return $real;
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
