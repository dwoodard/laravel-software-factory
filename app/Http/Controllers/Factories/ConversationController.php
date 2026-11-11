<?php

namespace App\Http\Controllers\Factories;

use App\Actions\StartWorkItemRun;
use App\Http\Controllers\Controller;
use App\Jobs\ReplyToConversation;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\Activity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Models\Conversation as SdkConversation;

class ConversationController extends Controller
{
    public function store(Request $request, FactoryInstance $factory, ConversationStore $store): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $agent = $factory->agents()->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['conversation' => 'This factory has no agent yet.']);

        $conversation = $factory->conversations()->create(['agent_id' => $agent->id, 'started_by_user_id' => $request->user()->id, 'title' => 'New conversation']);
        $store->storeConversation(SdkConversation::participantType($request->user()), SdkConversation::participantKey($request->user()), $conversation->title, $conversation->id);

        return redirect()->route('lsf.factories.show', ['factory' => $factory->uuid, 'conversation' => $conversation->id]);
    }

    public function message(Request $request, FactoryInstance $factory, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['message' => ['required', 'string', 'max:8000']]);

        $claimed = Conversation::query()->whereKey($conversation->id)->where('turn_status', '!=', 'thinking')->update([
            'turn_status' => 'thinking', 'pending_input' => $data['message'], 'turn_error' => null,
            'title' => $conversation->title === 'New conversation' ? Str::limit($data['message'], 60) : $conversation->title,
        ]);

        if ($claimed !== 1) {
            throw ValidationException::withMessages(['message' => 'The agent is still answering the last message.']);
        }

        ReplyToConversation::dispatch($conversation->id, $request->user()->id, $data['message']);
        Activity::record($factory, 'conversation.message', 'Message sent: '.Str::limit($data['message'], 80), $request->user(), "conversation:{$conversation->id}");

        return back();
    }

    public function workItem(Request $request, FactoryInstance $factory, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:20000']]);

        $item = FactoryOperations::for($factory)->workItemCreate(Actor::human($request->user()), [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'conversation_id' => $conversation->id,
        ]);

        return redirect()->route('lsf.factories.show', ['factory' => $factory->uuid, 'conversation' => $conversation->id, 'item' => $item->id]);
    }

    public function run(Request $request, FactoryInstance $factory, WorkItem $workItem, StartWorkItemRun $action): RedirectResponse
    {
        Gate::authorize('view', $factory);

        if (! $action->handle($workItem, $request->user())) {
            throw ValidationException::withMessages(['run' => 'This factory has no agent yet.']);
        }

        return redirect()->route('lsf.factories.show', ['factory' => $factory->uuid, 'item' => $workItem->id]);
    }
}
