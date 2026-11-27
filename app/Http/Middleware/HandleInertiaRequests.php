<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Models\User;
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
            'factoryLinks' => fn () => $request->user() ? self::factoryLinks($request->user()) : [],
            'hotkeys' => config('factory.hotkeys'),
            // What the last action reported back, read once by the page that asked for it.
            'flash' => fn () => ['compacted' => $request->hasSession() ? $request->session()->get('compacted') : null],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * Every factory the person reaches, by project, with each one's collections, so a collection's Settings tab has its
     * hotkey and its Cmd+K entry before Settings opens.
     *
     * @return list<array{uuid: string, name: string, project: string, collections: list<array{key: string, name: string}>}>
     */
    private static function factoryLinks(User $user): array
    {
        $links = [];
        foreach (Project::query()->visibleTo($user)->with(['factories:id,project_id,name,uuid', 'factories.collections:id,factory_id,key,name'])->orderBy('name')->get() as $project) {
            foreach ($project->factories as $factory) {
                $collections = [];
                foreach ($factory->collections as $collection) {
                    $collections[] = ['key' => $collection->key, 'name' => $collection->name];
                }
                $links[] = ['uuid' => $factory->uuid, 'name' => $factory->name, 'project' => $project->name, 'collections' => $collections];
            }
        }

        return $links;
    }
}
