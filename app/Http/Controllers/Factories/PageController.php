<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Page;
use App\Services\Activity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Pages are HTML the user (and, later, the agent) keeps for a factory. They are rendered only in a sandboxed iframe. */
class PageController extends Controller
{
    public function store(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'kind' => ['sometimes', 'in:page,folder'], 'parent_id' => ['nullable', 'integer'], 'html' => ['nullable', 'string', 'max:500000']]);
        $parent = isset($data['parent_id']) ? $factory->pages()->where('kind', 'folder')->whereKey($data['parent_id'])->firstOrFail() : null;

        $page = $factory->pages()->create(['title' => $data['title'], 'kind' => $data['kind'] ?? 'page', 'parent_id' => $parent?->id, 'html' => $data['html'] ?? '', 'updated_by' => $request->user()->name]);
        Activity::record($factory, 'page.created', "Page created: {$page->title}", $request->user(), "page:{$page->id}");

        return redirect()->route('lsf.factories.show', ['factory' => $factory->uuid, 'page' => $page->id]);
    }

    public function update(Request $request, FactoryInstance $factory, Page $page): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['title' => ['sometimes', 'string', 'max:255'], 'html' => ['sometimes', 'nullable', 'string', 'max:500000']]);
        $page->update($data + ['updated_by' => $request->user()->name]);
        Activity::record($factory, 'page.updated', "Page updated: {$page->title}", $request->user(), "page:{$page->id}");

        return back();
    }

    public function destroy(Request $request, FactoryInstance $factory, Page $page): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $page->delete();
        Activity::record($factory, 'page.deleted', "Page deleted: {$page->title}", $request->user());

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
}
