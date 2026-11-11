<?php

namespace App\Http\Controllers\Factories;

use App\Actions\StartWorkItemRun;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ConversationController extends Controller
{
    public function store(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);

        try {
            $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($request->user()));
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['conversation' => $e->getMessage()]);
        }

        return redirect()->route('lsf.factories.show', ['factory' => $factory->uuid, 'conversation' => $conversation->id]);
    }

    public function message(Request $request, FactoryInstance $factory, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['message' => ['required', 'string', 'max:8000']]);

        try {
            FactoryOperations::for($factory)->conversationSend(Actor::human($request->user()), $conversation, $data['message']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['message' => $e->getMessage()]);
        }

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
