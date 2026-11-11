<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Page;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Pages are HTML the user (and, later, the agent) keeps for a factory. They are rendered only in a sandboxed iframe. */
class PageController extends Controller
{
    public function store(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'kind' => ['sometimes', 'in:page,folder'], 'parent_id' => ['nullable', 'integer'], 'html' => ['nullable', 'string', 'max:500000']]);
        $page = $this->operations($factory)->pageCreate($this->actor($request), $data);

        return redirect()->route('lsf.factories.show', ['factory' => $factory->uuid, 'page' => $page->id]);
    }

    public function update(Request $request, FactoryInstance $factory, Page $page): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['title' => ['sometimes', 'string', 'max:255'], 'html' => ['sometimes', 'nullable', 'string', 'max:500000']]);
        $this->operations($factory)->pageUpdate($this->actor($request), $page, $data);

        return back();
    }

    public function move(Request $request, FactoryInstance $factory, Page $page): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['parent_id' => ['present', 'nullable', 'integer']]);

        try {
            $this->operations($factory)->pageMove($this->actor($request), $page, $data['parent_id']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['parent_id' => $e->getMessage()]);
        }

        return back();
    }

    public function moveMany(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer'], 'parent_id' => ['present', 'nullable', 'integer']]);

        try {
            $this->operations($factory)->pagesMove($this->actor($request), $data['ids'], $data['parent_id']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['parent_id' => $e->getMessage()]);
        }

        return back();
    }

    public function destroyMany(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $this->operations($factory)->pagesDelete($this->actor($request), $data['ids']);

        return redirect()->route('lsf.factories.show', $factory->uuid);
    }

    public function duplicate(Request $request, FactoryInstance $factory, Page $page): RedirectResponse
    {
        Gate::authorize('view', $factory);

        try {
            $copy = $this->operations($factory)->pageDuplicate($this->actor($request), $page);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['page' => $e->getMessage()]);
        }

        return redirect()->route('lsf.factories.show', ['factory' => $factory->uuid, 'page' => $copy->id]);
    }

    public function destroy(Request $request, FactoryInstance $factory, Page $page): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $this->operations($factory)->pageDelete($this->actor($request), $page);

        return redirect()->route('lsf.factories.show', $factory->uuid);
    }

    /** A button on a page sends a message to a conversation. It is labeled so the agent knows it came from a page. */
    public function send(Request $request, FactoryInstance $factory, Page $page, ConversationController $conversations): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['message' => ['required', 'string', 'max:2000'], 'conversation' => ['required', 'string']]);
        $conversation = $factory->conversations()->whereKey($data['conversation'])->firstOrFail();

        $request->merge(['message' => "[Button pressed on page \"{$page->title}\"] ".$data['message']]);

        return $conversations->message($request, $factory, $conversation);
    }

    private function operations(FactoryInstance $factory): FactoryOperations
    {
        return FactoryOperations::for($factory);
    }

    private function actor(Request $request): Actor
    {
        return Actor::human($request->user());
    }
}
