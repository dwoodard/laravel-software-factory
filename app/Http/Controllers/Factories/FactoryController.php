<?php

namespace App\Http\Controllers\Factories;

use App\FactoryJobs\JobCatalog;
use App\Http\Controllers\Api\WorkItemChangeSetController;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\ChangeSet;
use App\Models\Conversation;
use App\Models\FactoryBlueprint;
use App\Models\FactoryChange;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\Page;
use App\Models\Project;
use App\Models\SpecFeedback;
use App\Models\TemplateChange;
use App\Models\User;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\MetaFactory;
use App\Operations\OperationException;
use App\Operations\TeamRooms;
use App\Services\Activity;
use App\Services\Compaction;
use App\Services\Cost;
use App\Services\ModelCatalog;
use App\Support\AgentPresets;
use App\Support\Blueprints;
use App\Support\CommandExplainer;
use App\Support\Evidence;
use App\Support\MessagePresenter;
use App\Support\SelectedAgent;
use App\Workspaces\PullRequests;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Worktrees;
use Cron\CronExpression;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Ai\Models\ConversationMessage;

class FactoryController extends Controller
{
    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->orderBy('name')->with(['factories' => fn ($q) => $q->orderBy('name')
            ->with(['agents' => fn ($a) => $a->select(['id', 'factory_id', 'name', 'role'])->orderByRaw('role = ? desc', [Agent::LEAD])->orderBy('id')])
            ->withCount(['decisions as questions_waiting' => fn ($d) => $d->where('status', 'pending')])->withMax('events as active_at', 'created_at')])->get();
        $ids = $projects->flatMap(fn (Project $p) => $p->factories->pluck('id'));
        $approvals = ApprovalRequest::query()->whereIn('factory_id', $ids)->where('status', 'pending')->where('expires_at', '>', now())
            ->selectRaw('factory_id, count(*) as waiting')->groupBy('factory_id')->pluck('waiting', 'factory_id');
        $blueprints = FactoryBlueprint::query()->pluck('name', 'key');

        return Inertia::render('factories/Index', [
            // Each factory as a person needs to see it to choose where to go: whether it is live, who is on its team, what it
            // started from, when it last did something, and how much waits on them there.
            'projects' => $projects->map(fn (Project $p) => [
                'id' => $p->id,
                'name' => $p->name,
                // Whether this person may remove the project and its factories: its owners, and a server admin, who sees every project.
                'owner' => Gate::allows('delete', $p),
                'factories' => $p->factories->map(fn (FactoryInstance $f) => [
                    'uuid' => $f->uuid, 'name' => $f->name, 'mission' => $f->mission, 'meta' => $f->isMeta(),
                    'state' => $f->isRetired() ? 'retired' : ($f->stage() === 'empty' ? 'not-live' : 'live'),
                    'team' => $f->agents->pluck('name')->values(),
                    'from' => ($key = data_get($f->settings, 'blueprint.key')) ? ($blueprints[$key] ?? null) : null,
                    'waiting' => (int) $f->getAttribute('questions_waiting') + (int) ($approvals[$f->id] ?? 0),
                    'waiting_href' => ((int) $f->getAttribute('questions_waiting') + (int) ($approvals[$f->id] ?? 0)) > 0 ? self::waitingHref($f) : null,
                    'active_at' => $f->getAttribute('active_at') ? Carbon::parse($f->getAttribute('active_at'))->toIso8601String() : null,
                ])->values(),
            ])->values(),
            'presets' => collect(AgentPresets::all())->map(fn (array $p, string $key) => ['key' => $key, 'name' => $p['name'], 'mission' => $p['mission'], 'lifecycle' => $p['lifecycle']])->values(),
            // Teams a factory can start from, besides a lead alone: the active version of each blueprint, which the
            // meta-factory keeps. The meta-factory itself is offered until the server has one.
            // The empty blueprint is what the dialog's own "Empty factory" already gives a person, so it is not listed twice.
            'templates' => collect(Blueprints::activeKeys())->reject(fn (string $key) => $key === 'empty' || ($key === 'meta' && MetaFactory::find()))->map(fn (string $key) => Blueprints::active($key))->filter()->map(fn ($b) => ['key' => $b->key, 'name' => $b->name, 'description' => $b->description, 'version' => $b->version,
                // Who the team is, so a person picks by the team and not by a paragraph.
                'team' => ['Lead', ...array_map(fn (array $m): string => (string) ($m['name'] ?? AgentPresets::all()[$m['preset'] ?? '']['agent'] ?? 'Member'), (array) ($b->body['members'] ?? []))]])->values(),
        ]);
    }

    /** A member starts a factory in a project, from a preset or blank. It gets its lead agent at once. */
    public function store(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('view', $project);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'mission' => ['nullable', 'string', 'max:2000'],
            'preset' => ['nullable', Rule::in(array_keys(AgentPresets::all()))],
            'template' => ['nullable', Rule::in(Blueprints::activeKeys())],
        ]);
        $preset = $data['preset'] ?? null;
        $template = $data['template'] ?? null;
        $from = $preset ? AgentPresets::get($preset) : null;

        // A name is optional: without one the factory is named after its template, or its preset, or its lead.
        $name = trim((string) ($data['name'] ?? '')) ?: $project->defaultFactoryName($template ? (Blueprints::active($template)->name ?? 'Factory') : ($from['name'] ?? 'Empty factory'));
        $factory = $project->factories()->create([
            'name' => $name, 'slug' => $project->uniqueFactorySlug($name),
            'mission' => trim((string) ($data['mission'] ?? '')) ?: ($from['mission'] ?? ($template ? Blueprints::active($template)?->body['mission'] ?? null : null)),
            'lifecycle' => $from['lifecycle'] ?? 'persistent',
            'settings' => $preset ? ['preset' => $preset] : null,
        ]);
        $factory->createDefaultAgent($preset);
        Activity::record($factory, 'factory.created', "Factory created: {$factory->name}", $request->user());
        if ($template) {
            try {
                FactoryOperations::for($factory)->templateApply(Actor::human($request->user()), $template);
            } catch (OperationException $e) {
                throw ValidationException::withMessages(['template' => $e->getMessage()]);
            }
        }

        return redirect()->route('factory.show', $factory->uuid);
    }

    /** An owner deletes a factory with everything in it. The page asks for confirmation first. */
    public function destroy(FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('delete', $factory);
        $factory->delete();

        return redirect()->route('factory.index');
    }

    /**
     * Where the oldest thing waiting on the person in a factory is: the agent that asked, in the conversation it asked
     * from, where the question or approval shows above the message box. The factory's page when it asked from no
     * conversation.
     */
    public static function waitingHref(FactoryInstance $factory): string
    {
        $base = "/factories/{$factory->uuid}";
        $question = $factory->decisions()->where('status', 'pending')->with('agent:id,handle')->orderBy('id')->first();
        $approval = ApprovalRequest::query()->where('factory_id', $factory->id)->where('status', 'pending')->where('expires_at', '>', now())->orderBy('id')->first();
        $first = match (true) {
            $question && (! $approval || $question->created_at <= $approval->created_at) => ['m' => $question->agent?->handle, 'conversation' => $question->conversation_id],
            $approval !== null => ['m' => $factory->agents()->where('name', data_get($approval->requested_action, 'asked_by'))->value('handle'), 'conversation' => data_get($approval->requested_action, 'conversation')],
            default => [],
        };
        $query = http_build_query(array_filter($first));

        return $query === '' ? $base : "{$base}?{$query}";
    }

    /**
     * A project owner removes a project they are done with: its factories with everything in them, and the server's copy of
     * its code. The folder it came from is never touched. The project that holds the meta-factory is not removed here,
     * because that would take the team builder and every team in it with one click.
     */
    public function destroyProject(Project $project): RedirectResponse
    {
        Gate::authorize('delete', $project);
        if ($project->factories()->get()->contains(fn (FactoryInstance $f): bool => $f->isMeta())) {
            throw ValidationException::withMessages(['project' => "{$project->name} holds the Meta-factory, which builds every team. It is not removed from here."]);
        }
        $name = $project->name;
        $project->delete();

        return redirect()->route('factory.index')->with('success', "{$name} was removed.");
    }

    /** @return array<int, array<string, mixed>> */
    public static function approvalsPayload(FactoryInstance $factory, bool $pendingOnly = false): array
    {
        return ApprovalController::query($factory)->when($pendingOnly, fn ($q) => $q->where('status', 'pending'))->with('stepRun.workflowRun.workItem:id,title')->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('id')->limit(50)->get()->map(fn ($a) => [
            'id' => $a->id, 'status' => $a->status, 'summary' => $a->summary, 'action' => $a->requested_action, 'work_item' => $a->stepRun?->workflowRun?->workItem?->title, 'created_at' => $a->created_at?->toIso8601String(),
            // A command, step by step in plain words with what each one can do, from the factory's own reading of it.
            'explained' => data_get($a->requested_action, 'tool') === 'bash' && is_string($command = data_get($a->requested_action, 'arguments.command')) ? CommandExplainer::explain($command) : null,
        ])->values()->all();
    }

    /** @return array<int, array<string, mixed>> */
    public static function decisionsPayload(FactoryInstance $factory, bool $pendingOnly = false): array
    {
        return $factory->decisions()->when($pendingOnly, fn ($q) => $q->where('status', 'pending'))->with('agent:id,name,handle')->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('id')->limit(50)->get()->map(fn ($d) => [
            'id' => $d->id, 'status' => $d->status, 'question' => $d->question, 'options' => $d->options ?? [], 'answer' => $d->answer, 'assumed' => $d->assumed,
            'asked_by' => $d->agent?->name, 'created_at' => $d->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /** @return array<int, array<string, mixed>> */
    public static function activityPayload(FactoryInstance $factory): array
    {
        $events = $factory->events()->orderByDesc('id')->limit(100)->get();
        $undoable = FactoryOperations::for($factory)->undoable($events);

        return $events->map(fn (FactoryEvent $e) => [
            'id' => $e->id, 'actor' => $e->actor, 'kind' => $e->kind, 'subject' => $e->subject, 'summary' => $e->summary, 'at' => $e->getAttribute('created_at')?->toIso8601String(),
            'undoable' => in_array($e->id, $undoable, true),
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public static function subagentsPayload(FactoryInstance $factory): array
    {
        $owner = Gate::allows('update', $factory);

        return array_values(FactoryOperations::for($factory)->subagentList(20)->map(fn ($run) => $run->view(withCalls: true, withPayloads: $owner))->all());
    }

    /** @return array<int, array<string, mixed>> */
    public static function cronPayload(FactoryInstance $factory): array
    {
        return $factory->cronJobs()->orderBy('id')->get()->map(fn ($j) => [
            'id' => $j->id, 'name' => $j->name, 'schedule' => $j->schedule, 'prompt' => $j->prompt, 'enabled' => $j->enabled, 'last_run_at' => $j->getAttribute('last_run_at')?->toIso8601String(),
            'next_run_at' => $j->enabled && CronExpression::isValidExpression($j->schedule) ? (new CronExpression($j->schedule))->getNextRunDate(now())->format(DATE_ATOM) : null,
        ])->values()->all();
    }

    public function show(Request $request, FactoryInstance $factory): Response
    {
        Gate::authorize('view', $factory);

        $all = $factory->conversations()->orderByDesc('updated_at')->get();
        $team = FactoryOperations::for($factory)->team();

        // A conversation named in the link decides the agent, so a link to a member's conversation opens that member.
        $named = $request->query('conversation') ? $all->firstWhere('id', $request->query('conversation')) : null;
        $agent = ($named ? $team->firstWhere('id', $named->agent_id) : null) ?? SelectedAgent::for($request, $factory);
        $agent && SelectedAgent::remember($request, $factory, $agent);

        // Conversations whose agent is gone are kept with the lead, so nothing a person wrote disappears.
        $conversations = $all->filter(fn (Conversation $c) => $c->agent_id === $agent?->id || ($agent?->isLead() && ! $team->contains('id', $c->agent_id)))->values();
        $conversation = $named ?? $conversations->first();

        $items = $factory->workItems()->with('runs:id,work_item_id,status')->orderByDesc('id')->get();
        $pages = $factory->pages()->orderBy('kind')->orderBy('title')->get(['id', 'parent_id', 'agent_id', 'kind', 'title', 'updated_by', 'updated_at']);
        $cron = self::cronPayload($factory);
        $cost = Cost::today($factory);
        $next = collect($cron)->whereNotNull('next_run_at')->sortBy('next_run_at')->first();
        $item = $request->query('item') ? $items->firstWhere('id', (int) $request->query('item')) : null;

        return Inertia::render('factories/Show', [
            'factory' => ['uuid' => $factory->uuid, 'name' => $factory->name, 'mission' => $factory->mission, 'lifecycle' => $factory->lifecycle, 'status' => $factory->status, 'project' => $factory->project->name, 'template' => data_get($factory->settings, 'template'),
                // Empty until a person marks it live; retired when a person retired it. Either way it starts no work.
                'stage' => $factory->isRetired() ? 'retired' : $factory->stage(), 'blocked' => $factory->runBlocker()],
            'agent' => $agent ? self::agentSummary($agent) : null,
            'team' => $team->map(fn (Agent $a) => [
                'handle' => $a->handle, 'name' => $a->name, 'role' => $a->role, 'lane' => $a->lane, 'list' => $a->list(),
                'model' => $a->runtime === 'laravel-ai' ? ($a->model ?: config('factory.default_model')) : $a->runtime,
                'working' => $all->contains(fn (Conversation $c) => $c->agent_id === $a->id && $c->turn_status === 'thinking'),
                // What the agent last said about where it stands, with team_status.
                'status' => $a->status(),
                'conversations' => $all->where('agent_id', $a->id)->count(),
                'pages' => $pages->where('agent_id', $a->id)->where('kind', 'page')->count(),
                // What the agent turns out: the lead talks and passes work on, a member writes pages.
                'recent' => $a->isLead()
                    ? $all->where('agent_id', $a->id)->take(4)->map(fn (Conversation $c) => ['label' => $c->title, 'conversation' => $c->id])->values()
                    : $pages->where('agent_id', $a->id)->where('kind', 'page')->sortByDesc('updated_at')->take(4)->map(fn (Page $p) => ['label' => $p->title, 'page' => $p->id])->values(),
                'crons' => $a->isLead() ? collect($cron)->where('enabled', true)->count() : null,
                // Today's spend on this agent's answers. Tokens with no known price are counted apart, never as free.
                'cost_today' => round($cost['agents'][$a->id]['cost'] ?? 0, 4), 'tokens_today' => $cost['agents'][$a->id]['tokens'] ?? 0, 'unpriced_tokens_today' => $cost['agents'][$a->id]['unpriced_tokens'] ?? 0,
                'current' => $a->id === $agent?->id,
            ])->values(),
            'teamLimit' => (int) config('factory.team.max_members'),
            'presets' => collect(AgentPresets::all())->map(fn (array $p, string $key) => ['key' => $key, 'name' => $p['name'], 'mission' => $p['mission']])->values(),
            'cost' => ['total' => round($cost['total'], 4), 'tokens' => $cost['tokens'], 'unpriced_tokens' => $cost['unpriced_tokens']],
            // The team's shared conversations, and the one that is open in the focus pane (?open=C-1).
            'rooms' => collect($rooms = TeamRooms::for($factory)->list())->where('status', '!=', 'archived')->values(),
            'room' => ($open = collect($rooms)->firstWhere('ref', strtoupper((string) $request->query('open')))) ? TeamRooms::for($factory)->view($factory->rooms()->where('number', (int) substr($open['ref'], 2))->firstOrFail()) : null,
            'me' => TeamRooms::for($factory)->personName($request->user()),
            'conversations' => $this->conversationList($conversations, $conversation),
            'conversation' => $conversation ? self::conversationPayload($conversation) : null,
            // What agents changed in the factory's copy in conversations, so the person sees it and how to take it.
            'copy' => fn () => WorkingCopy::for($factory)->changes(),
            // The person's checkout and each agent's own worktree, with their links, for an open agent with the Worktrees harness.
            'worktrees' => fn () => $agent?->hasWorktrees() ? Worktrees::for($factory) : [],
            // Open GitHub pull requests from this factory's agent branches, waiting for the person's review.
            'pullRequests' => fn () => $agent?->hasWorktrees() ? PullRequests::for($factory) : [],
            'workItems' => $items->map(fn (WorkItem $w) => ['id' => $w->id, 'title' => $w->title, 'status' => $w->status, 'conversation_id' => $w->conversation_id, 'runs' => $w->runs->count(), 'created_at' => $w->created_at?->toIso8601String()])->values(),
            'selectedItem' => $item ? $this->itemPayload($item) : null,
            'can' => ['manage' => Gate::allows('update', $factory)],
            'pages' => $pages->values(),
            // The next scheduled job, for the status line: the team is idle until then.
            'nextJob' => $next ? ['name' => $next['name'], 'at' => $next['next_run_at']] : null,
            'page' => ($page = $request->query('page') ? $factory->pages()->find((int) $request->query('page')) : null) ? ['id' => $page->id, 'title' => $page->title, 'kind' => $page->kind, 'html' => (string) $page->html, 'updated_by' => $page->updated_by, 'evidence' => $page->evidence ? $page->evidence + ['summary' => Evidence::summary($page->evidence)] : null] : null,
            'pendingApprovals' => ApprovalController::query($factory)->where('status', 'pending')->count(),
            // Approvals agents are waiting on, shown above the message box so the person says yes or no where they are.
            'approvals' => self::approvalsPayload($factory, true),
            // Questions agents are waiting on. The agent pane shows them where the person is looking.
            'decisions' => self::decisionsPayload($factory, true),
            'pendingDecisions' => $factory->decisions()->where('status', 'pending')->count(),
            // Where the oldest thing waiting on the person is, so "waiting for you" goes straight to it.
            'waitingAt' => fn () => self::waitingHref($factory),
            // Deletes and dismissals agents made without the person, until the person undoes or keeps them.
            'doneWithoutYou' => FactoryOperations::for($factory)->doneWithoutYou(),
            'context' => $conversation && $agent ? $this->contextPayload($conversation, $agent) : null,
            'theme' => FactoryOperations::for($factory)->theme($agent),
            // The open agent's one list, when it keeps one (the meta-factory's keeper: blueprints; an owner: its factory's
            // changes), and what the focus pane shows from it.
            'agentList' => fn () => $this->agentListPayload($factory, $agent),
            // A job in progress, for the top bar: in the meta-factory, the newest template change that is not done.
            'runningJob' => fn () => $factory->isMeta() && ($c = TemplateChange::query()->where('meta_factory_id', $factory->id)->whereIn('status', TemplateChange::OPEN)->latest('id')->first())
                ? ['name' => JobCatalog::find('template-change')?->name(), 'detail' => "CH-{$c->id} {$c->title}: ".str_replace('_', ' ', $c->status), 'blueprint' => $c->blueprint_key] : null,
            'blueprint' => fn () => $factory->isMeta() && is_string($key = $request->query('blueprint')) ? $this->metaFocus(fn () => MetaFactory::for($factory)->blueprintDetail($key, $request->query('v') ? (int) $request->query('v') : null)) : null,
            'change' => fn () => $factory->isMeta() && $request->query('change') ? $this->changeFocus($factory, (int) $request->query('change')) : null,
            // The newest place an agent pointed the person's screen at, in the last minute. The page moves there once.
            'focus' => fn () => ($e = $factory->events()->where('kind', 'ui.focus')->where('created_at', '>=', now()->subMinute())->latest('id')->first())
                ? ['id' => $e->id, 'query' => data_get($e->payload, 'query'), 'url' => data_get($e->payload, 'url'), 'by' => $e->actor] : null,
            'active' => $all->contains(fn (Conversation $c) => in_array($c->turn_status, ['thinking', 'stopping'], true))
                || $items->contains(fn (WorkItem $w) => $w->runs->contains(fn ($r) => in_array($r->status, ['pending', 'running'], true))),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function agentListPayload(FactoryInstance $factory, ?Agent $agent): ?array
    {
        $list = $agent?->list();
        if ($list === 'blueprints' && $factory->isMeta()) {
            return ['kind' => 'blueprints', 'blueprints' => MetaFactory::for($factory)->blueprintList()];
        }
        if ($list === 'changes' && $factory->isMeta() && ($owned = MetaFactory::for($factory)->factories()->whereKey((int) data_get($agent->settings, 'owns_factory_id'))->first())) {
            return ['kind' => 'changes', 'factory' => ['name' => $owned->name, 'uuid' => $owned->uuid], 'changes' => FactoryOperations::for($owned)->changes(50)];
        }
        if ($list === 'changes') {
            // The owner's factory is gone or out of reach: the pane says so instead of showing a list it cannot fill.
            return ['kind' => 'changes', 'factory' => null, 'changes' => []];
        }

        return $list ? ['kind' => $list] : null;
    }

    /**
     * @param  \Closure(): array<string, mixed>  $read
     * @return array<string, mixed>|null
     */
    private function metaFocus(\Closure $read): ?array
    {
        try {
            return $read();
        } catch (OperationException) {
            return null;
        }
    }

    /** @return array<string, mixed>|null a change in a factory one of the meta-factory's owners owns */
    private function changeFocus(FactoryInstance $meta, int $id): ?array
    {
        $owned = array_keys(MetaFactory::for($meta)->owners());
        $change = FactoryChange::query()->whereIn('factory_id', $owned)->whereKey($id)->first();
        if (! $change) {
            return null;
        }
        $row = collect(FactoryOperations::for($change->factoryInstance)->changes(500))->firstWhere('id', $change->id);

        return $row ? $row + ['factory' => ['name' => $change->factoryInstance->name, 'uuid' => $change->factoryInstance->uuid]] : null;
    }

    /** @return array<string, mixed> */
    private function contextPayload(Conversation $conversation, Agent $agent): array
    {
        $settings = Compaction::settings($agent);
        $tokens = Compaction::tokens($conversation, $agent);

        return ['tokens' => $tokens, 'window' => $settings['window'], 'pct' => min(100, round($tokens / max(1, $settings['window']) * 100, 1)),
            'compact_at_pct' => $settings['compact_at_pct'], 'force_at_pct' => $settings['force_at_pct'], 'bar' => $settings['bar'], 'estimated' => true,
            // Only the factory agent runtime is compacted. A CLI keeps its own session.
            'compaction' => $settings['compaction'] && $agent->runtime === 'laravel-ai', 'compacted' => $conversation->compacted_through !== null];
    }

    /**
     * What the conversation picker lists. A conversation still called "New conversation" is named after its first
     * message, and an empty one is left out unless it is the open one. The newest 200 are listed.
     *
     * @param  Collection<int, Conversation>  $conversations
     * @return array<int, array{id: string, title: string, turn_status: string, at: string|null}>
     */
    private function conversationList($conversations, ?Conversation $current): array
    {
        $shown = $conversations->take(200);
        $first = DB::table('agent_conversation_messages')->whereIn('conversation_id', $shown->pluck('id'))->where('role', 'user')
            ->orderBy('created_at')->get(['conversation_id', 'content'])->unique('conversation_id')->pluck('content', 'conversation_id');

        return $shown->map(function (Conversation $c) use ($first, $current) {
            $named = $c->title !== 'New conversation';
            if (! $named && ! isset($first[$c->id]) && $c->id !== $current?->id) {
                return null;
            }

            return [
                'id' => $c->id, 'turn_status' => $c->turn_status, 'at' => $c->updated_at?->toIso8601String(),
                'title' => $named ? $c->title : (isset($first[$c->id]) ? FactoryOperations::plainTitle((string) $first[$c->id]) : 'New conversation'),
            ];
        })->filter()->values()->all();
    }

    /**
     * What the Agent pane shows about the agent. A CLI runtime has its own provider and model, so the factory defaults
     * (an Ollama or LM Studio model) must not be shown for it. No model means the CLI's own default.
     *
     * @return array<string, mixed>
     */
    public static function agentSummary(Agent $agent): array
    {
        $who = ['handle' => $agent->handle, 'role' => $agent->role, 'lane' => $agent->lane, 'list' => $agent->list(), 'harnesses' => $agent->harnesses(), 'chat_lines' => Compaction::settings($agent)['chat_lines']];

        if ($agent->runtime !== 'laravel-ai') {
            return $who + ['name' => $agent->name, 'runtime' => $agent->runtime, 'provider' => null, 'model' => $agent->model ?: null, 'vision' => null];
        }

        $provider = $agent->provider ?: config('factory.default_provider');
        $model = $agent->model ?: config('factory.default_model');

        return $who + ['name' => $agent->name, 'runtime' => $agent->runtime, 'provider' => $provider, 'model' => $model, 'vision' => app(ModelCatalog::class)->visionOf((string) $provider, $model)];
    }

    /** @return array<string, mixed> */
    public static function conversationPayload(Conversation $conversation): array
    {
        $messages = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)->whereIn('role', ['user', 'assistant'])
            ->orderBy('created_at')->orderBy('id')->get();
        $presenter = new MessagePresenter($conversation);
        $authors = User::query()->whereIn('id', $messages->map(fn (ConversationMessage $m) => $m->getAttribute('participant_id'))->filter())->pluck('name', 'id');

        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'turn_status' => $conversation->turn_status,
            'at' => $conversation->updated_at?->toIso8601String(),
            'pending_input' => $conversation->pending_input,
            // Messages up to this one were summarized. The agent no longer sees them word for word.
            'compacted_through' => $conversation->compacted_through,
            'summary' => $conversation->summary,
            'turn_error' => $conversation->turn_error,
            'messages' => $messages->map(fn (ConversationMessage $m) => $presenter->present($m, $authors->all()))->filter()->values(),
            // The message being answered now, shown like the stored ones: a team conversation's news or a person's answer as such.
            'pending' => $conversation->turn_status === 'thinking' && $conversation->pending_input ? self::pending($presenter, $conversation) : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function pending(MessagePresenter $presenter, Conversation $conversation): ?array
    {
        $message = (new ConversationMessage)->forceFill(['id' => 'pending', 'conversation_id' => $conversation->id, 'role' => 'user', 'content' => $conversation->pending_input, 'attachments' => []]);
        $shown = $presenter->present($message, []);

        return $shown === null ? null : ['author' => $shown['subagent'] ? $shown['author'] : 'You'] + $shown;
    }

    /**
     * Who made a work item and where, for its header: the agent or person from the log, and the team conversation it
     * came out of, or the one-to-one conversation's title when it came from one.
     *
     * @return array{by: string|null, room: array{ref: string, title: string}|null, conversation_title: string|null}
     */
    private static function origin(WorkItem $item): array
    {
        $actor = FactoryEvent::query()->where('factory_id', $item->factory_id)->where('kind', 'work-item.created')->where('subject', "work-item:{$item->id}")->orderBy('id')->value('actor');
        $room = $item->conversation_id ? DB::table('factory_room_members')->join('factory_rooms', 'factory_rooms.id', '=', 'factory_room_members.room_id')
            ->where('factory_room_members.conversation_id', $item->conversation_id)->where('factory_rooms.factory_id', $item->factory_id)->first(['factory_rooms.number', 'factory_rooms.title']) : null;

        return [
            'by' => $actor ? Str::after((string) $actor, 'agent:') : null,
            'room' => $room ? ['ref' => "C-{$room->number}", 'title' => (string) $room->title] : null,
            'conversation_title' => $item->conversation_id && ! $room ? Conversation::query()->whereKey($item->conversation_id)->value('title') : null,
        ];
    }

    /** The owner opening a work item whose change waits for them starts their review. */
    private static function opened(ChangeSet $set): ChangeSet
    {
        $user = request()->user();
        $user && Gate::forUser($user)->allows('update', $set->factoryInstance) && FactoryOperations::for($set->factoryInstance)->changeSetOpened(Actor::human($user), $set);

        return $set->refresh();
    }

    /** @return array<string, mixed> */
    private function itemPayload(WorkItem $item): array
    {
        // The owner opening a drafted spec starts their review of it, which the trial measures.
        $user = request()->user();
        $item->spec_status === 'draft' && $item->spec_opened_at === null && $user && Gate::forUser($user)->allows('update', $item->factoryInstance)
            && WorkItem::query()->whereKey($item->id)->whereNull('spec_opened_at')->update(['spec_opened_at' => now()]);

        $item->load(['runs' => fn ($q) => $q->orderByDesc('id')->with(['steps', 'agent:id,name'])]);

        return [
            'id' => $item->id,
            'title' => $item->title,
            'description' => $item->description,
            'status' => $item->status,
            'conversation_id' => $item->conversation_id,
            'created_at' => $item->created_at?->toIso8601String(),
            'origin' => self::origin($item),
            'spec' => [
                'status' => $item->spec_status, 'goal' => $item->goal, 'scope' => $item->scope, 'approved_by' => $item->specApprovedBy?->name, 'source' => $item->source,
                'drafted_by' => $item->spec_drafted_by, 'sent_back_at' => $item->spec_sent_back_at?->toIso8601String(),
                // What a person changed in the lead's drafts or sent back, newest first, so the pane shows the spec's history.
                'feedback' => $item->specFeedback()->with('user:id,name')->latest('id')->limit(20)->get()->map(fn (SpecFeedback $f) => [
                    'id' => $f->id, 'kind' => $f->kind, 'note' => $f->note, 'by' => $f->user?->name, 'at' => $f->created_at?->toIso8601String(),
                ] + $f->diff())->values(),
                'criteria' => $item->criteria()->get(['id', 'position', 'text', 'kind', 'check_name', 'check_arg', 'files', 'status', 'detail'])->toArray(),
                'checks' => array_keys(FactoryOperations::for($item->factoryInstance)->checks()),
            ],
            'changeSet' => ($set = $item->changeSets()->latest('id')->first()) ? WorkItemChangeSetController::present(self::opened($set)) + [
                'patch' => $set->patch_path && Storage::disk('local')->exists($set->patch_path) ? Str::limit((string) Storage::disk('local')->get($set->patch_path), 200_000, "\n[patch cut]") : null,
            ] : null,
            'runs' => $item->runs->map(fn ($r) => [
                'id' => $r->id, 'status' => $r->status, 'agent' => $r->agent?->name, 'started_at' => $r->getAttribute('started_at')?->toIso8601String(), 'finished_at' => $r->getAttribute('finished_at')?->toIso8601String(),
                'steps' => $r->steps->map(fn ($s) => ['key' => $s->step_key, 'type' => $s->type, 'status' => $s->status, 'seconds' => ($began = data_get($s->input, 'started_at') ? Carbon::parse(data_get($s->input, 'started_at')) : $r->getAttribute('started_at')) && $s->status !== 'running' && $s->status !== 'pending' ? max(0, (int) abs($s->updated_at->diffInSeconds($began))) : null, 'runtime' => data_get($s->input, 'runtime'), 'model' => data_get($s->input, 'model'), 'output' => ($text = MessagePresenter::stripLeak((string) data_get($s->output, 'text'))) !== '' ? $text : null, 'error' => $s->error])->values(),
            ])->values(),
        ];
    }
}
