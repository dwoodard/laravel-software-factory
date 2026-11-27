<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Operations\TemplateChanges;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A person's decisions in the meta-factory: activating or retiring a blueprint version, and moving a running factory to a
 * newer one. Only the meta-factory's project owner decides; an upgrade also needs ownership of the factory it changes.
 */
class BlueprintController extends Controller
{
    public function activate(Request $request, FactoryInstance $factory, string $key, int $version): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => MetaFactory::for($factory)->blueprintActivate(Actor::human($request->user()), $key, $version, $reason));
    }

    public function retire(Request $request, FactoryInstance $factory, string $key, int $version): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => MetaFactory::for($factory)->blueprintRetire(Actor::human($request->user()), $key, $version, $reason));
    }

    public function upgrade(Request $request, FactoryInstance $factory, string $target): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $version = $request->validate(['version' => ['nullable', 'integer', 'min:1']])['version'] ?? null;

        return $this->act(function () use ($request, $factory, $target, $version) {
            $meta = MetaFactory::for($factory);
            $running = $meta->factoryFind($target);
            Gate::authorize('update', $running);

            return $meta->upgrade(Actor::human($request->user()), $running, $version !== null ? (int) $version : null);
        });
    }

    /** A person chooses the factory that builds template changes, or none. */
    public function builder(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $id = $request->validate(['factory' => ['nullable', 'string', 'max:64']])['factory'] ?? null;

        return $this->act(function () use ($request, $factory, $id) {
            $builder = $id ? MetaFactory::for($factory)->factoryFind($id) : null;
            $builder && Gate::authorize('update', $builder);
            TemplateChanges::for($factory)->builderSet(Actor::human($request->user()), $builder);
        });
    }

    public function abandon(Request $request, FactoryInstance $factory, int $change): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;

        return $this->act(fn () => TemplateChanges::for($factory)->abandon(Actor::human($request->user()), $change, $reason));
    }

    private function act(Closure $operation): RedirectResponse
    {
        try {
            $operation();
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['blueprint' => $e->getMessage()]);
        }

        return back();
    }
}
