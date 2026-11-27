<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Operations\TemplateChanges;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * The server's blueprints through the API, for the CLI. Anyone who can see the meta-factory reads them; only its project's
 * owner activates or retires a version, or upgrades a factory, which they must own too.
 */
class BlueprintController extends Controller
{
    public function index(): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('view', $meta);

        return response()->json(['data' => ['blueprints' => MetaFactory::blueprintsView(), 'factories' => MetaFactory::for($meta)->factoryList()]]);
    }

    public function activate(Request $request, string $key, int $version): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => ['blueprint' => MetaFactory::for($meta)->blueprintActivate(Actor::human($request->user()), $key, $version, $reason)->ref(), 'status' => 'active']);
    }

    public function retire(Request $request, string $key, int $version): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => ['blueprint' => MetaFactory::for($meta)->blueprintRetire(Actor::human($request->user()), $key, $version, $reason)->ref(), 'status' => 'retired']);
    }

    public function upgrade(Request $request, FactoryInstance $factory): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        Gate::authorize('update', $factory);
        $version = $request->validate(['version' => ['nullable', 'integer', 'min:1']])['version'] ?? null;

        return $this->act(fn () => MetaFactory::for($meta)->upgrade(Actor::human($request->user()), MetaFactory::for($meta)->factoryFind($factory->id), $version !== null ? (int) $version : null));
    }

    /**
     * A person spins up an empty factory in a project of theirs, from any repo where they ran factory init: their own call is
     * their yes. The meta-factory must reach the project (they share an owner).
     */
    public function spinUp(Request $request, Project $project): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $project);
        $data = $request->validate(['blueprint' => ['required', 'string', 'max:64'], 'name' => ['nullable', 'string', 'max:255'], 'mission' => ['nullable', 'string', 'max:2000']]);

        return $this->act(function () use ($request, $meta, $project, $data) {
            $factory = MetaFactory::for($meta)->spinUp(Actor::human($request->user()), $data['blueprint'], (string) ($data['name'] ?? ''), $data['mission'] ?? null, $project->id);

            return ['id' => $factory->id, 'uuid' => $factory->uuid, 'name' => $factory->name, 'slug' => $factory->slug, 'stage' => $factory->stage(), 'blueprint' => $factory->blueprint(),
                'url' => route('factory.show', $factory->uuid), 'report' => data_get($factory->settings, 'spin_up.steps', [])];
        });
    }

    public function changes(): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('view', $meta);
        $ops = TemplateChanges::for($meta);

        return response()->json(['data' => ['builder' => $ops->builder()?->only(['id', 'uuid', 'name']), 'template_changes' => $ops->list()]]);
    }

    public function builder(Request $request): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        $id = $request->validate(['factory_id' => ['nullable', 'integer']])['factory_id'] ?? null;

        return $this->act(function () use ($request, $meta, $id) {
            $builder = $id ? MetaFactory::for($meta)->factoryFind((int) $id) : null;
            $builder && Gate::authorize('update', $builder);
            TemplateChanges::for($meta)->builderSet(Actor::human($request->user()), $builder);

            return ['builder' => $builder?->only(['id', 'uuid', 'name'])];
        });
    }

    public function abandon(Request $request, int $change): JsonResponse
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => TemplateChanges::for($meta)->present(TemplateChanges::for($meta)->abandon(Actor::human($request->user()), $change, $reason)));
    }

    /** An accepted direct template change's patch, for `factory blueprints pull`: what the person takes onto the server. */
    public function patch(int $change): Response
    {
        $meta = $this->meta();
        Gate::authorize('update', $meta);
        $c = TemplateChanges::for($meta)->find($change);
        abort_unless($c->isDirect() && in_array($c->status, ['accepted', 'landed', 'activated'], true), 422, "CH-{$c->id} is {$c->status}. Only an accepted change the keeper wrote is pulled.");
        abort_unless($c->patch_path && Storage::disk('local')->exists($c->patch_path), 404, 'This change has no patch.');

        return response((string) Storage::disk('local')->get($c->patch_path), 200, ['Content-Type' => 'text/x-patch; charset=utf-8']);
    }

    private function meta(): FactoryInstance
    {
        return MetaFactory::find() ?? abort(404, 'This server has no meta-factory. Start one from the Meta-factory template.');
    }

    /** @param  Closure(): array<string, mixed>  $operation */
    private function act(Closure $operation): JsonResponse
    {
        try {
            return response()->json(['data' => $operation()]);
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], match ($e->reason) {
                'not_found' => 404, 'denied' => 403, default => 422
            });
        }
    }
}
