<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Operations\FactoryOperations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Ai\Models\ConversationMessage;

class FactoryController extends Controller
{
    public function index(Request $request): Response
    {
        $projects = Project::query()->visibleTo($request->user())->with('factories')->orderBy('name')->get();

        return Inertia::render('factories/Index', [
            'projects' => $projects->map(fn (Project $p) => [
                'name' => $p->name,
                'factories' => $p->factories->map(fn (FactoryInstance $f) => [
                    'uuid' => $f->uuid, 'name' => $f->name, 'mission' => $f->mission, 'lifecycle' => $f->lifecycle, 'status' => $f->status,
                ])->values(),
            ])->values(),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public static function approvalsPayload(FactoryInstance $factory): array
    {
        return ApprovalController::query($factory)->with('stepRun.workflowRun.workItem:id,title')->orderByDesc('id')->limit(50)->get()->map(fn ($a) => [
            'id' => $a->id, 'status' => $a->status, 'summary' => $a->summary, 'action' => $a->requested_action, 'work_item' => $a->stepRun?->workflowRun?->workItem?->title, 'created_at' => $a->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /** @return array<int, array<string, mixed>> */
    public static function activityPayload(FactoryInstance $factory): array
    {
        return $factory->events()->orderByDesc('id')->limit(100)->get()->map(fn (FactoryEvent $e) => [
            'id' => $e->id, 'actor' => $e->actor, 'kind' => $e->kind, 'subject' => $e->subject, 'summary' => $e->summary, 'at' => $e->getAttribute('created_at')?->toIso8601String(),
        ])->values()->all();
    }

    /** @return array<int, array<string, mixed>> */
    public static function cronPayload(FactoryInstance $factory): array
    {
        return $factory->cronJobs()->orderBy('id')->get()->map(fn ($j) => [
            'id' => $j->id, 'name' => $j->name, 'schedule' => $j->schedule, 'prompt' => $j->prompt, 'enabled' => $j->enabled, 'last_run_at' => $j->getAttribute('last_run_at')?->toIso8601String(),
        ])->values()->all();
    }

    public function show(Request $request, FactoryInstance $factory): Response
    {
        Gate::authorize('view', $factory);

        $conversations = $factory->conversations()->orderByDesc('updated_at')->get();
        $conversation = $request->query('conversation')
            ? $conversations->firstWhere('id', $request->query('conversation'))
            : $conversations->first();

        $items = $factory->workItems()->with('runs:id,work_item_id,status')->orderByDesc('id')->get();
        $item = $request->query('item') ? $items->firstWhere('id', (int) $request->query('item')) : null;
        $agent = $factory->agents()->orderBy('id')->first();

        return Inertia::render('factories/Show', [
            'factory' => ['uuid' => $factory->uuid, 'name' => $factory->name, 'mission' => $factory->mission, 'lifecycle' => $factory->lifecycle, 'status' => $factory->status, 'project' => $factory->project->name],
            'agent' => $agent ? ['name' => $agent->name, 'runtime' => $agent->runtime, 'provider' => $agent->provider ?: config('lsf.default_provider'), 'model' => $agent->model ?: config('lsf.default_model')] : null,
            'conversations' => $conversations->map(fn (Conversation $c) => ['id' => $c->id, 'title' => $c->title, 'turn_status' => $c->turn_status])->values(),
            'conversation' => $conversation ? self::conversationPayload($conversation) : null,
            'workItems' => $items->map(fn (WorkItem $w) => ['id' => $w->id, 'title' => $w->title, 'status' => $w->status, 'conversation_id' => $w->conversation_id, 'runs' => $w->runs->count()])->values(),
            'selectedItem' => $item ? $this->itemPayload($item) : null,
            'can' => ['manage' => Gate::allows('update', $factory)],
            'pages' => $factory->pages()->orderBy('kind')->orderBy('title')->get(['id', 'parent_id', 'kind', 'title', 'updated_by', 'updated_at'])->values(),
            'page' => ($page = $request->query('page') ? $factory->pages()->find((int) $request->query('page')) : null) ? ['id' => $page->id, 'title' => $page->title, 'kind' => $page->kind, 'html' => (string) $page->html, 'updated_by' => $page->updated_by] : null,
            'pendingApprovals' => ApprovalController::query($factory)->where('status', 'pending')->count(),
            'context' => $conversation && $agent ? $this->contextPayload($conversation, $agent) : null,
            'theme' => FactoryOperations::for($factory)->theme(),
            'active' => $conversations->contains('turn_status', 'thinking')
                || $items->contains(fn (WorkItem $w) => $w->runs->contains(fn ($r) => in_array($r->status, ['pending', 'running'], true))),
        ]);
    }

    /** @return array<string, mixed> */
    private function contextPayload(Conversation $conversation, Agent $agent): array
    {
        $chars = ConversationMessage::query()->where('conversation_id', $conversation->id)->whereIn('role', ['user', 'assistant'])->get()
            ->sum(fn (ConversationMessage $m) => mb_strlen((string) $m->content)) + mb_strlen((string) $agent->instructions);
        $settings = ($agent->context ?? []) + ['window' => config('lsf.default_context_window'), 'compact_at_pct' => 70, 'force_at_pct' => 90, 'bar' => 'inline'];
        $tokens = (int) ceil($chars / 4);

        return ['tokens' => $tokens, 'window' => (int) $settings['window'], 'pct' => min(100, round($tokens / max(1, (int) $settings['window']) * 100, 1)),
            'compact_at_pct' => (int) $settings['compact_at_pct'], 'force_at_pct' => (int) $settings['force_at_pct'], 'bar' => $settings['bar'], 'estimated' => true];
    }

    /** @return array<string, mixed> */
    public static function conversationPayload(Conversation $conversation): array
    {
        $messages = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)->whereIn('role', ['user', 'assistant'])
            ->orderBy('created_at')->orderBy('id')->get();
        $authors = User::query()->whereIn('id', $messages->map(fn (ConversationMessage $m) => $m->getAttribute('participant_id'))->filter())->pluck('name', 'id');

        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'turn_status' => $conversation->turn_status,
            'pending_input' => $conversation->pending_input,
            'turn_error' => $conversation->turn_error,
            'messages' => $messages->map(fn (ConversationMessage $m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => (string) $m->content,
                'author' => $m->role === 'user' ? ($authors[$m->getAttribute('participant_id')] ?? 'Someone') : 'Agent',
                'at' => $m->getAttribute('created_at')?->toIso8601String(),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function itemPayload(WorkItem $item): array
    {
        $item->load(['runs' => fn ($q) => $q->orderByDesc('id')->with(['steps', 'agent:id,name'])]);

        return [
            'id' => $item->id,
            'title' => $item->title,
            'description' => $item->description,
            'status' => $item->status,
            'conversation_id' => $item->conversation_id,
            'runs' => $item->runs->map(fn ($r) => [
                'id' => $r->id, 'status' => $r->status, 'agent' => $r->agent?->name, 'started_at' => $r->getAttribute('started_at')?->toIso8601String(), 'finished_at' => $r->getAttribute('finished_at')?->toIso8601String(),
                'steps' => $r->steps->map(fn ($s) => ['key' => $s->step_key, 'type' => $s->type, 'status' => $s->status, 'attempts' => $s->attempts, 'output' => data_get($s->output, 'text'), 'error' => $s->error])->values(),
            ])->values(),
        ];
    }
}
