<?php

namespace App\Providers;

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\CronJob;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\Page;
use App\Models\Project;
use App\Models\StepRun;
use App\Models\SubagentRun;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Policies\ProjectScopedPolicy;
use App\Policies\ToolPolicy;
use App\Services\ModelLoading\LmStudioLoader;
use App\Services\ModelLoading\LoadState;
use App\Services\ModelLoading\ModelLoaders;
use App\Services\ModelLoading\OllamaLoader;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Each provider kind brings its own loader. To support another, implement ModelLoader and add it here.
        $this->app->tag([LmStudioLoader::class, OllamaLoader::class], 'factory.model-loaders');
        $this->app->when(ModelLoaders::class)->needs('$loaders')->giveTagged('factory.model-loaders');
        $this->app->singleton(LoadState::class);

        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthorization();

        // `php artisan dev` (just dev, factory server start) also runs the scheduler, which recovery and scheduled jobs need.
        if (class_exists(DevCommands::class)) {
            DevCommands::artisan('schedule:work', 'scheduler');
            // Workers keep the code they started with, so a change did nothing until a restart. This one restarts them when a file changes.
            DevCommands::artisan('horizon:listen', 'horizon');
        }
    }

    /** Project membership decides access. Admins pass every check. */
    protected function configureAuthorization(): void
    {
        Gate::before(fn (User $user) => $user->isFactoryAdmin() ? true : null);

        foreach ([Project::class, FactoryInstance::class, Conversation::class, CronJob::class, Page::class, FactoryEvent::class, Agent::class, WorkItem::class, WorkflowRun::class, StepRun::class, ApprovalRequest::class, SubagentRun::class] as $model) {
            Gate::policy($model, ProjectScopedPolicy::class);
        }

        Gate::policy(ToolDefinition::class, ToolPolicy::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
