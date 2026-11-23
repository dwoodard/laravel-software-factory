<?php

namespace App\Http\Middleware;

use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
                'isAdmin' => (bool) $request->user()?->isFactoryAdmin(),
            ],
            // Where the command palette can jump to, on every page.
            'factoryLinks' => fn () => $request->user()
                ? Project::query()->visibleTo($request->user())->with('factories:id,project_id,name,uuid')->orderBy('name')->get()
                    ->flatMap(fn (Project $p) => $p->factories->map(fn ($f) => ['uuid' => $f->uuid, 'name' => $f->name, 'project' => $p->name]))->values()->all()
                : [],
            'hotkeys' => config('factory.hotkeys'),
            // What the last action reported back, read once by the page that asked for it.
            'flash' => fn () => ['compacted' => $request->hasSession() ? $request->session()->get('compacted') : null],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
