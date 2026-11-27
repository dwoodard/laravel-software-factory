<?php

namespace App\Http\Controllers\Factories;

use App\Agents\FactoryAgent;
use App\FactoryJobs\JobCatalog;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Preference;
use App\Models\ToolDefinition;
use App\Models\WorkflowRun;
use App\Operations\Actor;
use App\Operations\Collections;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Operations\TeamRooms;
use App\Operations\TemplateChanges;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\AgentRuntimes\CliRuntime;
use App\Services\Compaction;
use App\Services\ModelCapabilities;
use App\Services\ModelCatalog;
use App\Services\TraceReport;
use App\Services\UsageReport;
use App\Support\SelectedAgent;
use App\Tools\ToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The four agent controls (context, model, tools, prompt) for the agent a person is looking at: the lead unless they switched. Owners only. */
class FactorySettingsController extends Controller
{
    public function agent(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $agent = SelectedAgent::for($request, $factory) ?? throw ValidationException::withMessages(['agent' => 'This factory has no agent.']);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'lane' => ['sometimes', 'nullable', 'string', 'max:500'],
            'duty' => ['sometimes', 'string', 'in:'.implode(',', Agent::DUTIES)],
            'runtime' => ['sometimes', 'in:laravel-ai,codex-cli,claude-cli'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'provider' => ['sometimes', 'nullable', 'string', 'max:64'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reasoning' => ['sometimes', 'nullable', 'in:low,medium,high'],
            'context' => ['sometimes', 'array'],
            'context.window' => ['sometimes', 'integer', 'min:1024', 'max:2000000'],
            'context.compact_at_pct' => ['sometimes', 'integer', 'min:10', 'max:95'],
            'context.force_at_pct' => ['sometimes', 'integer', 'min:20', 'max:99', 'gt:context.compact_at_pct'],
            'context.bar' => ['sometimes', 'in:inline,full,hidden'],
            'context.compaction' => ['sometimes', 'boolean'],
            'context.chat_lines' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $ops = [];
        foreach (['name', 'lane', 'runtime', 'instructions', 'provider', 'model', 'reasoning'] as $key) {
            if (array_key_exists($key, $data)) {
                $ops[$key] = $data[$key];
            }
        }
        foreach (['window' => 'context_window', 'compact_at_pct' => 'compact_at_pct', 'force_at_pct' => 'force_at_pct', 'bar' => 'context_bar', 'compaction' => 'compaction', 'chat_lines' => 'chat_lines'] as $from => $to) {
            if (isset($data['context']) && array_key_exists($from, $data['context'])) {
                $ops[$to] = $data['context'][$from];
            }
        }

        try {
            $ops && FactoryOperations::for($factory)->agentSettingsUpdate(Actor::human($request->user()), $agent, $ops + ['reason' => $data['reason'] ?? null]);
            isset($data['duty']) && FactoryOperations::for($factory)->agentDutySet(Actor::human($request->user()), $agent, $data['duty'], $data['reason'] ?? null);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['context' => $e->getMessage()]);
        }

        return back();
    }

    /** Everything the settings popup shows, as JSON, so the popup can open on any page of the app. */
    public function bundle(Request $request, FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);

        $agent = SelectedAgent::for($request, $factory);
        // The open conversation, so the Prompt tab can show the summary the agent is given for it.
        $conversation = is_string($request->query('conversation')) ? $factory->conversations()->where('agent_id', $agent?->id)->find($request->query('conversation')) : null;
        // The popup steps from one agent to the next with ?m=. Remembering it makes the next save act on the agent shown.
        $agent && $request->query('m') && SelectedAgent::remember($request, $factory, $agent);

        $rooms = TeamRooms::for($factory);

        return response()->json([
            'settings' => self::payload($factory, $agent),
            'team' => FactoryOperations::for($factory)->team()->map(fn (Agent $a) => ['handle' => $a->handle, 'name' => $a->name])->values(),
            // The whole prompt as the agent is given it, section by section, with a size estimated from length.
            'prompt' => $agent ? array_map(fn (array $section) => $section + ['tokens' => (int) ceil(mb_strlen($section['text']) / 4)], FactoryAgent::sections($agent, $conversation)) : [],
            // The Team section: the name the team calls this person, every team conversation, and the rules for how the team talks.
            'collaboration' => ['name' => $rooms->personName($request->user()), 'account' => $request->user()->name],
            'rooms' => $rooms->list(),
            'conversation_prompt' => ['text' => $rooms->prompt(), 'custom' => filled($factory->conversation_prompt), 'template' => TeamRooms::TEMPLATE, 'tokens' => (int) ceil(mb_strlen($rooms->prompt()) / 4)],
            'preferences' => FactoryOperations::for($factory)->preferences()->map(fn (Preference $p) => ['id' => $p->id, 'text' => $p->text, 'by' => $p->created_by])->values(),
            // Each collection the factory's blueprint gave it, with its newest records, for the Collections tab.
            'collections' => array_map(fn (array $c): array => $c + ['items' => Collections::for($factory)->records($c['key'], 50, full: true)], Collections::for($factory)->list()),
            'jobs' => self::jobsPayload($factory),
            // The open agent's own jobs: prebuilt workflows it runs, each with Run now when it is code only.
            'agent_jobs' => $agent ? JobCatalog::for($agent) : [],
            // Every harness: its key and what it lets an agent do, for the Harness tab.
            'harness_catalog' => ToolRegistry::HARNESSES,
            'approvals' => FactoryController::approvalsPayload($factory),
            'decisions' => FactoryController::decisionsPayload($factory),
            // The project's named commands, which agents run with run_check. Only an owner can change them.
            'commands' => (object) FactoryOperations::for($factory)->checks(),
            'activity' => FactoryController::activityPayload($factory),
            'changes' => FactoryOperations::for($factory)->changes(),
            // The meta-factory's list: every blueprint with its versions and change log, and the factories it reaches.
            'meta' => $factory->isMeta() ? ['blueprints' => MetaFactory::blueprintsView(), 'factories' => MetaFactory::for($factory)->factoryList(),
                'builder' => TemplateChanges::for($factory)->builder()?->uuid, 'template_changes' => TemplateChanges::for($factory)->list()] : null,
            'cron' => FactoryController::cronPayload($factory),
            'subagents' => FactoryController::subagentsPayload($factory),
            'subagent_defaults' => config('factory.subagents'),
            'traces' => TraceReport::for($factory),
            'usage' => ['7' => UsageReport::for($factory, 7), '30' => UsageReport::for($factory, 30)],
            'theme' => FactoryOperations::for($factory)->theme($agent),
            'can_manage' => Gate::allows('update', $factory),
        ]);
    }

    /**
     * The newest runs of this factory: scheduled jobs that fired and work items someone ran.
     *
     * @return list<array<string, mixed>>
     */
    public static function jobsPayload(FactoryInstance $factory): array
    {
        return array_values(WorkflowRun::query()->whereIn('work_item_id', $factory->workItems()->select('id'))->with(['workItem:id,title', 'agent:id,name', 'steps:id,workflow_run_id,status,error'])
            ->orderByDesc('id')->limit(40)->get()->map(fn (WorkflowRun $run) => [
                'id' => $run->id, 'item' => $run->work_item_id, 'title' => $run->workItem?->title, 'agent' => $run->agent?->name, 'status' => $run->status,
                'scheduled' => str_starts_with((string) $run->workItem?->title, 'Scheduled: '),
                'started_at' => $run->getAttribute('started_at')?->toIso8601String(), 'finished_at' => $run->getAttribute('finished_at')?->toIso8601String(),
                'error' => $run->steps->firstWhere('status', 'failed')?->error,
            ])->all());
    }

    public function preferenceStore(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['text' => ['required', 'string', 'max:500']]);

        try {
            FactoryOperations::for($factory)->preferenceCreate(Actor::human($request->user()), $data['text']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['preference' => $e->getMessage()]);
        }

        return back();
    }

    public function preferenceUpdate(Request $request, FactoryInstance $factory, int $preference): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['text' => ['required', 'string', 'max:500']]);

        try {
            $ops = FactoryOperations::for($factory);
            $ops->preferenceUpdate(Actor::human($request->user()), $ops->preferenceFind($preference), $data['text']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['preference' => $e->getMessage()]);
        }

        return back();
    }

    /** A person deletes one record of a collection. */
    public function collectionRecordDestroy(Request $request, FactoryInstance $factory, string $collection, int $record): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            Collections::for($factory)->delete(Actor::human($request->user()), $collection, $record);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['collection' => $e->getMessage()]);
        }

        return back();
    }

    public function preferenceDestroy(Request $request, FactoryInstance $factory, int $preference): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            $ops = FactoryOperations::for($factory);
            $ops->preferenceDelete(Actor::human($request->user()), $ops->preferenceFind($preference));
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['preference' => $e->getMessage()]);
        }

        return back();
    }

    public function theme(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['theme' => ['required', Rule::in(FactoryOperations::THEMES)]]);
        // The theme is the open agent's own, like every other setting in the popup.
        FactoryOperations::for($factory)->themeSet(Actor::human($request->user()), $data['theme'], SelectedAgent::for($request, $factory));

        return back();
    }

    public function tools(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $agent = SelectedAgent::for($request, $factory) ?? throw ValidationException::withMessages(['agent' => 'This factory has no agent.']);
        $data = $request->validate(['tools' => ['present', 'array'], 'tools.*.id' => ['required', 'integer', 'exists:factory_tools,id'], 'tools.*.enabled' => ['sometimes', 'boolean']]);

        $tools = [];
        foreach ($data['tools'] as $tool) {
            $tools[(int) $tool['id']] = (bool) ($tool['enabled'] ?? true);
        }
        FactoryOperations::for($factory)->agentToolsSet(Actor::human($request->user()), $agent, $tools, $request->input('reason'));

        return back();
    }

    /** A person gives the agent the one list it keeps in the resources pane (blueprints, a change log), or takes it away. */
    public function list(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $agent = SelectedAgent::for($request, $factory) ?? throw ValidationException::withMessages(['agent' => 'This factory has no agent.']);
        $data = $request->validate(['list' => ['present', 'nullable', 'string', Rule::in(self::listsFor($factory, $agent))]]);
        FactoryOperations::for($factory)->agentListSet(Actor::human($request->user()), $agent, $data['list']);

        return back();
    }

    /**
     * The lists this agent can keep: the blueprints in a meta-factory, and the change log of the factory it owns.
     *
     * @return list<string>
     */
    public static function listsFor(FactoryInstance $factory, Agent $agent): array
    {
        return array_values(array_filter([
            $factory->isMeta() ? 'blueprints' : null,
            data_get($agent->settings, 'owns_factory_id') ? 'changes' : null,
        ]));
    }

    /** The models each configured provider offers, for the dropdowns. `?refresh=1` asks the providers again. */
    public function models(Request $request, FactoryInstance $factory, ModelCatalog $catalog): JsonResponse
    {
        Gate::authorize('view', $factory);

        return response()->json(['providers' => $catalog->all($request->boolean('refresh'))]);
    }

    /**
     * Whether a CLI runtime is signed in on this server, and the command that signs it in. Asked on demand because
     * checking runs the CLI. The answer is kept for 30 seconds, and `?refresh=1` asks again.
     */
    public function runtimeStatus(Request $request, FactoryInstance $factory, AgentRuntimeRegistry $runtimes): JsonResponse
    {
        Gate::authorize('view', $factory);
        $runtime = $request->validate(['runtime' => ['required', 'in:codex-cli,claude-cli']])['runtime'];
        $cli = $runtimes->for($runtime);
        abort_unless($cli instanceof CliRuntime, 404);

        $request->boolean('refresh') && Cache::forget("factory.runtime-status.{$runtime}");

        return response()->json([
            'runtime' => $runtime,
            'signed_in' => Cache::remember("factory.runtime-status.{$runtime}", now()->addSeconds(30), fn () => $cli->available()),
            'command' => $cli->signInCommand(),
            'models' => $cli->models(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function payload(FactoryInstance $factory, ?Agent $agent = null): array
    {
        $agent ??= $factory->lead();
        $enabled = $agent ? DB::table('factory_agent_tool')->where('agent_id', $agent->id)->pluck('enabled', 'tool_id')->all() : [];
        $own = array_diff_key(ToolRegistry::forFactory($factory), ToolRegistry::all());

        return [
            'agent' => $agent ? [
                'name' => $agent->name, 'handle' => $agent->handle, 'role' => $agent->role, 'duty' => $agent->duty, 'lane' => $agent->lane, 'runtime' => $agent->runtime, 'instructions' => $agent->instructions, 'provider' => $agent->provider, 'model' => $agent->model, 'reasoning' => $agent->reasoning,
                'defaults' => ['provider' => config('factory.default_provider'), 'model' => config('factory.default_model')],
                'tools_supported' => app(ModelCapabilities::class)->supportsTools($agent->provider, $agent->model),
                'context' => Compaction::settings($agent),
                'list' => $agent->list(),
                'lists' => self::listsFor($factory, $agent),
            ] : null,
            // A collection's tools are its factory's own: another factory's notes_save is not listed here. The description
            // and arguments come from this factory's collection, since two factories may define the same key differently.
            'tools' => ToolDefinition::query()->orderBy('name')->get()
                ->filter(fn ($t) => data_get($t->contract, 'collection') === null || isset($own[$t->name]))
                ->map(fn ($t) => [
                    'id' => $t->id, 'name' => $t->name, 'version' => $t->version, 'approved' => $t->approved,
                    'description' => isset($own[$t->name]) ? $own[$t->name]->description() : data_get($t->contract, 'description'),
                    'group' => isset($own[$t->name]) ? $own[$t->name]->group() : data_get($t->contract, 'group', 'Other'),
                    'params' => isset($own[$t->name]) ? ToolRegistry::paramsOf($own[$t->name]) : data_get($t->contract, 'params', []),
                    'enabled' => (bool) ($enabled[$t->id] ?? false),
                ])->values(),
        ];
    }
}
