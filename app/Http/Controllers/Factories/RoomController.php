<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\OperationException;
use App\Operations\TeamRooms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** What a person does in the team's conversations: post, rename, close and archive, set their name and the team's conversation prompt. */
class RoomController extends Controller
{
    /** Post into a conversation as yourself. @handle or @all in the text names who must answer. */
    public function message(Request $request, FactoryInstance $factory, string $room): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['text' => ['required', 'string', 'max:8000']]);

        try {
            $rooms = TeamRooms::for($factory);
            $rooms->post(Actor::human($request->user()), $rooms->find($room), $data['text']);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['room' => $e->getMessage()]);
        }

        return back();
    }

    public function update(Request $request, FactoryInstance $factory, string $room): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['title' => ['sometimes', 'string', 'max:120'], 'status' => ['sometimes', 'in:open,closed,archived']]);

        try {
            $rooms = TeamRooms::for($factory);
            $rooms->update(Actor::human($request->user()), $rooms->find($room), $data);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['room' => $e->getMessage()]);
        }

        return back();
    }

    /** The name the team calls you by in this project. Empty goes back to your account name. */
    public function collaboration(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:40', 'regex:/\A[^\n\r"<>\[\]]*\z/']]);
        TeamRooms::for($factory)->personNameUpdate($request->user(), $data['name'] ?? null);

        return back();
    }

    /** How the team talks. Empty goes back to the built-in text. */
    public function prompt(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate(['text' => ['nullable', 'string', 'max:8000']]);
        TeamRooms::for($factory)->promptUpdate(Actor::human($request->user()), $data['text'] ?? null);

        return back();
    }
}
