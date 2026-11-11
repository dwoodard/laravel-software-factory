<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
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
            'conversation' => $conversation ? $this->conversationPayload($conversation) : null,
            'workItems' => $items->map(fn (WorkItem $w) => ['id' => $w->id, 'title' => $w->title, 'status' => $w->status, 'conversation_id' => $w->conversation_id, 'runs' => $w->runs->count()])->values(),
            'selectedItem' => $item ? $this->itemPayload($item) : null,
            'active' => $conversations->contains('turn_status', 'thinking')
                || $items->contains(fn (WorkItem $w) => $w->runs->contains(fn ($r) => in_array($r->status, ['pending', 'running'], true))),
        ]);
    }

    /** @return array<string, mixed> */
    private function conversationPayload(Conversation $conversation): array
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
