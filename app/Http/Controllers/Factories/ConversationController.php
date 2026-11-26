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
use App\Services\ImageUploads;
use App\Support\SelectedAgent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ConversationController extends Controller
{
    public function store(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);
        // A starter prompt on an empty factory opens the conversation and sends its first message in one step.
        $first = trim((string) ($request->validate(['message' => ['nullable', 'string', 'max:8000']])['message'] ?? ''));

        try {
            $ops = FactoryOperations::for($factory);
            $conversation = $ops->conversationStart(Actor::human($request->user()), SelectedAgent::for($request, $factory));
            $first !== '' && $ops->conversationSend(Actor::human($request->user()), $conversation, $first);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['conversation' => $e->getMessage()]);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid, 'conversation' => $conversation->id]);
    }

    public function message(Request $request, FactoryInstance $factory, Conversation $conversation, ?ImageUploads $uploads = null): RedirectResponse
    {
        $uploads ??= app(ImageUploads::class);
        Gate::authorize('view', $factory);
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:8000'],
            'images' => ['sometimes', 'array', 'max:'.ImageUploads::MAX_COUNT],
            'images.*' => ['file'],
        ]);
        $files = $request->file('images', []);
        $text = trim((string) ($data['message'] ?? ''));

        if ($text === '' && ! $files) {
            throw ValidationException::withMessages(['message' => 'Write a message or attach a picture.']);
        }

        $stored = [];
        try {
            foreach ($files as $file) {
                $stored[] = $uploads->store($factory, $file);
            }
            FactoryOperations::for($factory)->conversationSend(Actor::human($request->user()), $conversation, $text !== '' ? $text : 'Here is the attached picture.', $stored);
        } catch (OperationException $e) {
            ImageUploads::forget($stored);

            throw ValidationException::withMessages(['message' => $e->getMessage()]);
        }

        return back();
    }

    /** Summarize the older messages now, so the conversation takes up less of the model's window. */
    public function compact(Request $request, FactoryInstance $factory, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('view', $factory);

        try {
            $done = FactoryOperations::for($factory)->conversationCompact(Actor::human($request->user()), $conversation);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['conversation' => $e->getMessage()]);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['conversation' => 'The summary could not be written: '.$e->getMessage()]);
        }

        return back()->with('compacted', $done);
    }

    public function stop(Request $request, FactoryInstance $factory, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('view', $factory);

        try {
            FactoryOperations::for($factory)->conversationStop(Actor::human($request->user()), $conversation);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['conversation' => $e->getMessage()]);
        }

        return back();
    }

    public function destroy(Request $request, FactoryInstance $factory, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            FactoryOperations::for($factory)->conversationDelete(Actor::human($request->user()), $conversation);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['conversation' => $e->getMessage()]);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid]);
    }

    public function destroyWorkItem(Request $request, FactoryInstance $factory, WorkItem $workItem): RedirectResponse
    {
        Gate::authorize('update', $factory);

        try {
            FactoryOperations::for($factory)->workItemDelete(Actor::human($request->user()), $workItem);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['delete' => $e->getMessage()]);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid]);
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

        return redirect()->route('factory.show', ['factory' => $factory->uuid, 'conversation' => $conversation->id, 'item' => $item->id]);
    }

    public function run(Request $request, FactoryInstance $factory, WorkItem $workItem, StartWorkItemRun $action): RedirectResponse
    {
        Gate::authorize('view', $factory);

        try {
            $started = $action->handle($workItem, $request->user());
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['run' => $e->getMessage()]);
        }
        if (! $started) {
            throw ValidationException::withMessages(['run' => 'This factory has no agent yet.']);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid, 'item' => $workItem->id]);
    }

    public function dismiss(Request $request, FactoryInstance $factory, WorkItem $workItem): RedirectResponse
    {
        Gate::authorize('view', $factory);

        try {
            FactoryOperations::for($factory)->workItemDismiss(Actor::human($request->user()), $workItem);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['dismiss' => $e->getMessage()]);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid]);
    }

    /** Dismisses the work items a person is looking at. The page sends the ids in its current view. */
    public function clear(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);

        try {
            FactoryOperations::for($factory)->workItemsClear(Actor::human($request->user()), array_values(array_map('intval', $data['ids'])));
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['clear' => $e->getMessage()]);
        }

        return redirect()->route('factory.show', ['factory' => $factory->uuid]);
    }
}
