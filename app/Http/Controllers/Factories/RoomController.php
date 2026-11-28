<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\OperationException;
use App\Operations\TeamRooms;
use App\Services\ImageUploads;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** What a person does in the team's conversations: post, rename, close and archive, set their name and the team's conversation prompt. */
class RoomController extends Controller
{
    /** Start a conversation with the members picked, or with the lead when none are. A first message is optional. */
    public function store(Request $request, FactoryInstance $factory): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:8000'],
            'title' => ['nullable', 'string', 'max:120'],
            'to' => ['nullable', 'array', 'max:12'],
            'to.*' => ['string', 'max:60'],
            'conversation' => ['nullable', 'uuid'],
        ]);

        try {
            $room = TeamRooms::for($factory)->start(Actor::human($request->user()), array_values($data['to'] ?? []), $data['text'] ?? null, $data['title'] ?? null);
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['room' => $e->getMessage()]);
        }

        // Open on the new conversation, with the chat the person had open still beside it.
        return redirect()->route('factory.show', array_filter(['factory' => $factory->uuid, 'open' => $room->ref(), 'conversation' => $data['conversation'] ?? null]));
    }

    /** Post into a conversation as yourself, with up to four pictures. @handle or @all in the text names who must answer. */
    public function message(Request $request, FactoryInstance $factory, string $room, ImageUploads $uploads): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:8000'],
            'images' => ['sometimes', 'array', 'max:'.ImageUploads::MAX_COUNT],
            'images.*' => ['file'],
        ]);
        $files = $request->file('images', []);
        $text = trim((string) ($data['text'] ?? ''));

        if ($text === '' && ! $files) {
            throw ValidationException::withMessages(['room' => 'Write a message or attach a picture.']);
        }

        $stored = [];
        try {
            $rooms = TeamRooms::for($factory);
            $found = $rooms->find($room);
            foreach ($files as $file) {
                $stored[] = $uploads->store($factory, $file);
            }
            $rooms->post(Actor::human($request->user()), $found, $text !== '' ? $text : 'Here is the attached picture.', $stored);
        } catch (OperationException $e) {
            ImageUploads::forget($stored);

            throw ValidationException::withMessages(['room' => $e->getMessage()]);
        }

        return back();
    }

    /** Bring more of the team into a conversation that is already going. */
    public function invite(Request $request, FactoryInstance $factory, string $room): RedirectResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['handles' => ['required', 'array', 'min:1', 'max:12'], 'handles.*' => ['string', 'max:60']]);

        try {
            $rooms = TeamRooms::for($factory);
            $rooms->invite(Actor::human($request->user()), $rooms->find($room), array_values($data['handles']));
        } catch (OperationException $e) {
            throw ValidationException::withMessages(['room' => $e->getMessage()]);
        }

        return back();
    }

    /** Take a member out of a conversation. The lead always stays. */
    public function dismiss(Request $request, FactoryInstance $factory, string $room, string $handle): RedirectResponse
    {
        Gate::authorize('view', $factory);

        try {
            $rooms = TeamRooms::for($factory);
            $rooms->dismiss(Actor::human($request->user()), $rooms->find($room), $handle);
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
