<?php

use App\Agents\FactoryAgent;
use App\Jobs\ReplyToConversation;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Room;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\TeamRooms;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Models\ConversationMessage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A lead, the members "docs" and "api", and the lead's conversation with a person. */
function roomTeam(User $owner): array
{
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $docs = $ops->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);
    $api = $ops->teamAdd(Actor::human($owner), ['name' => 'API', 'lane' => 'Owns the HTTP API.']);

    return [$factory, $docs, $api, $ops->conversationStart(Actor::human($owner))];
}

/** The agent's own conversation for a room, where the room's messages arrive. */
function placeIn(Room $room, Agent $agent): ?Conversation
{
    return Conversation::query()->find($room->members()->where('agent_id', $agent->id)->value('conversation_id'));
}

function heard(?Conversation $conversation, string $role = 'user'): array
{
    return $conversation ? ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', $role)->orderBy('created_at')->orderBy('id')->pluck('content')->all() : [];
}

test('every agent has the conversation tools and is given the rules for how the team talks', function () {
    [$factory, $docs] = roomTeam(User::factory()->create(['name' => 'Ada']));
    $lead = $factory->lead();

    expect($lead->tools()->pluck('name')->all())->toContain('team_send', 'team_read')
        ->and($docs->tools()->pluck('name')->all())->toContain('team_send', 'team_read')
        ->and($docs->conversationRules())->toContain('## How this team talks', 'Your handle is @docs', '("Docs, how is it going?")')->toContain('The people of this project: Ada.')
        ->and(collect(FactoryAgent::sections($docs))->pluck('key')->all())->toContain('conversation')
        ->and($lead->teamRules())->toContain('team_send');

    // A person's own wording replaces the built-in text for every member, and an agent without the tool is told nothing.
    TeamRooms::for($factory)->promptUpdate(Actor::human(User::first()), 'Answer {{member_handle}} in one word.');
    expect($docs->conversationRules())->toStartWith('Answer docs in one word.')->toContain('The people of this project')
        ->and($factory->fresh()->conversation_prompt)->toBe('Answer {{member_handle}} in one word.');
    TeamRooms::for($factory->fresh())->promptUpdate(Actor::human(User::first()), '');
    expect($factory->fresh()->conversation_prompt)->toBeNull();

    $docs->tools()->updateExistingPivot($docs->tools()->where('name', 'team_send')->value('factory_tools.id'), ['enabled' => false]);
    expect($docs->conversationRules())->toBe('')
        ->and(teamFactory(User::factory()->create())->lead()->conversationRules())->toBe('');
});

test('the lead pings the team in one conversation, each member reads it, and the answers come back to the lead', function () {
    $owner = User::factory()->create(['name' => 'Ada']);
    [$factory, $docs, $api, $mine] = roomTeam($owner);
    $lead = $factory->lead();

    FactoryAgent::fake(['Docs here.', 'API here.']);
    $sent = callTool('team_send', $lead, ['title' => 'Team ping', 'to' => ['all'], 'text' => 'Are you up?'], $mine, $owner);

    $room = $factory->rooms()->firstOrFail();
    expect($sent)->toMatchArray(['conversation' => 'C-1', 'title' => 'Team ping', 'to' => ['docs', 'api']])
        ->and($room->members()->count())->toBe(3)->and($room->messages()->count())->toBe(1)
        ->and(heard(placeIn($room, $docs))[0])->toContain('[Team conversation C-1 "Team ping". In it: lead (Lead), docs (Docs), api (API). You are docs.', '<message from="lead" to="docs, api">', 'Are you up?')
        // A member that is named is told to do the work first, and nothing about staying quiet.
        ->and(heard(placeIn($room, $docs))[0])->toContain('One of them asks something of you. Do that work now with your tools')->not->toContain('None of them names you')
        ->and(heard(placeIn($room, $docs), 'assistant'))->toBe(['Docs here.'])
        ->and(heard(placeIn($room, $api), 'assistant'))->toBe(['API here.'])
        // The lead's place in the room is the conversation it sent from, and nothing has come back to it yet.
        ->and(placeIn($room, $lead)->id)->toBe($mine->id)->and(heard($mine))->toBe([]);

    // A member answers the lead in the room. Only the lead is given a turn for it.
    FactoryAgent::fake(['Docs is up.']);
    // With nobody named, an answer goes to whoever asked.
    expect(callTool('team_send', $docs, ['conversation' => 'C-1', 'text' => 'Up and idle.'], placeIn($room, $docs), $owner)['to'])->toBe(['lead']);
    expect(heard($mine))->toHaveCount(1)->and(heard($mine)[0])->toContain('You are lead.', 'tell them in a line or two what came in', '<message from="docs" to="lead">', 'Up and idle.')->not->toContain('you stayed quiet')
        ->and(heard($mine, 'assistant'))->toBe(['Docs is up.'])
        ->and(heard(placeIn($room, $api)))->toHaveCount(1)
        ->and($factory->events()->where('kind', 'team.message')->count())->toBe(2);
    $this->travel(1)->seconds();

    // A member that names every other member is answering, so its message goes to whoever asked and gives the rest no turn.
    FactoryAgent::fake(['Noted.']);
    expect(callTool('team_send', $api, ['conversation' => 'C-1', 'to' => ['lead', 'docs'], 'text' => 'Up as well.'], placeIn($room, $api), $owner)['to'])->toBe(['lead'])
        ->and(heard(placeIn($room, $docs)))->toHaveCount(1);

    // The member that was not named reads what it missed the next time something is delivered to it.
    FactoryAgent::fake(['API is up too.']);
    callTool('team_send', $lead, ['conversation' => 'c-1', 'to' => ['api'], 'text' => 'And you?'], $mine, $owner);
    expect(heard(placeIn($room, $api))[1])->toContain('<message from="docs" to="lead">', 'Up and idle.', '<message from="lead" to="api">', 'And you?')->not->toContain('Are you up?', 'Up as well.');

    // The lead lists and reads the conversation, and sees nothing it has not read.
    expect(callTool('team_read', $lead, [])['conversations'][0])->toMatchArray(['conversation' => 'C-1', 'members' => ['lead', 'docs', 'api'], 'messages' => 4, 'unread' => 0])
        ->and(callTool('team_read', $api, ['conversation' => 'C-1'])['messages'][1])->toBe(['from' => 'docs', 'to' => ['lead'], 'text' => 'Up and idle.']);

    // In each agent's own chat the delivery is shown as the room's messages, with the room to open.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$mine->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.messages.0.author', 'C-1 Team ping')->where('conversation.messages.0.room', 'C-1')->where('conversation.messages.0.content', "**docs** to lead\n\nUp and idle.\n\n_No tool calls before this message, so anything it says about the project is unchecked._")
        // The same message as a card: names, not handles, and a sender that read nothing marked as unchecked.
        ->where('conversation.messages.0.notes', [['from' => 'Docs', 'to' => 'Lead', 'text' => 'Up and idle.', 'tools' => null, 'read' => null, 'unchecked' => true]]));
});

test('a person posts in a conversation: a mention asks that member, and no mention lets every member judge', function () {
    $owner = User::factory()->create(['name' => 'Ada']);
    [$factory, $docs, $api, $mine] = roomTeam($owner);
    FactoryAgent::fake(['ok', 'ok']);
    callTool('team_send', $factory->lead(), ['title' => 'Routes', 'to' => ['all'], 'text' => 'Count the routes.'], $mine, $owner);
    $room = $factory->rooms()->firstOrFail();
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/collaboration", ['name' => 'Dan'])->assertRedirect();

    FactoryAgent::fake(['Twelve.']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/messages", ['text' => '@docs how many did you find?'])->assertRedirect();
    expect(heard(placeIn($room, $docs))[1])->toContain('<message from="Dan, a person" to="docs">', '@docs how many did you find?')
        ->and(heard(placeIn($room, $api)))->toHaveCount(1)->and(heard($mine))->toBe([]);

    // An answer to a person names nobody and gives no member a turn: the person reads the conversation.
    expect(callTool('team_send', $docs, ['conversation' => 'C-1', 'text' => 'Twelve.'], placeIn($room, $docs), $owner)['to'])->toBe(['Dan'])
        ->and(callTool('team_send', $docs, ['conversation' => 'C-1', 'to' => ['Dan'], 'text' => 'Twelve, counted twice.'], placeIn($room, $docs), $owner)['to'])->toBe(['Dan'])
        ->and(heard($mine))->toBe([])->and(heard(placeIn($room, $api)))->toHaveCount(1);

    // A post that names nobody, soon after one that did, goes on to the same member.
    FactoryAgent::fake(['Done.']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/messages", ['text' => 'ok do that'])->assertRedirect();
    expect(heard(placeIn($room, $docs)))->toHaveCount(3)->and(heard(placeIn($room, $docs))[2])->toContain('<message from="Dan, a person" to="docs">', 'ok do that')
        ->and(heard(placeIn($room, $api)))->toHaveCount(1)->and(heard($mine))->toBe([]);

    // Later, with nobody named, every member reads it and judges whether it is theirs.
    $this->travel(20)->minutes();
    FactoryAgent::fake(['Not mine.', 'Not mine.', 'Not mine.']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/messages", ['text' => 'Who owns the changelog?'])->assertRedirect();
    expect(heard(placeIn($room, $docs)))->toHaveCount(4)->and(heard(placeIn($room, $api)))->toHaveCount(2)->and(heard($mine))->toHaveCount(1)
        ->and(heard($mine)[0])->toContain('to="nobody by name"', 'Who owns the changelog?')
        ->and(heard(placeIn($room, $api))[1])->toContain('None of them names you. Read them')->not->toContain('Do that work now');

    // The lead answers a person's open question to the person, and cannot post to a member without naming one.
    expect(callTool('team_send', $factory->lead(), ['conversation' => 'C-1', 'text' => 'Docs owns it.'], $mine, $owner)['to'])->toBe(['Dan']);
    FactoryAgent::fake(['ok']);
    callTool('team_send', $docs, ['conversation' => 'C-1', 'to' => ['lead'], 'text' => 'I do.'], placeIn($room, $docs), $owner);
    expect(callTool('team_send', $factory->lead(), ['conversation' => 'C-1', 'text' => 'Thanks, Docs.'], $mine, $owner)['error'])->toContain('Name in to the members who must act', 'tell the person in your answer instead');

    // The page lists the conversation and shows the open one with who wrote what.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?open=C-1")->assertInertia(fn (Assert $page) => $page
        ->where('me', 'Dan')->has('rooms', 1)->where('rooms.0.ref', 'C-1')->where('rooms.0.group', true)->where('rooms.0.count', 8)->where('rooms.0.members.0.handle', 'lead')
        ->where('room.title', 'Routes')->has('room.messages', 8)
        ->where('room.messages.0.handle', 'lead')->where('room.messages.0.to', ['docs', 'api'])
        ->where('room.messages.1.author', 'Dan')->where('room.messages.1.role', 'person')->where('room.messages.1.to', ['docs']));
});

test('a person posts pictures in a conversation: members whose model can see get them, others are told, and the thread shows them', function () {
    Storage::fake('local');
    Cache::flush();
    config(['ai.providers.lmstudio' => ['driver' => 'openai', 'key' => 'k', 'url' => 'http://lm.test:1234/v1', 'catalog' => 'lmstudio']]);
    Http::fake(['lm.test:1234/api/v0/models' => Http::response(['data' => [
        ['id' => 'text-only', 'type' => 'llm', 'capabilities' => ['tool_use'], 'max_context_length' => 8192, 'state' => 'loaded'],
    ]]), '*' => Http::response(['data' => [], 'models' => []])]);
    $owner = User::factory()->create(['name' => 'Ada']);
    [$factory, $docs, $api] = roomTeam($owner);
    $api->update(['provider' => 'lmstudio', 'model' => 'text-only']);
    $room = TeamRooms::for($factory)->start(Actor::human($owner), ['docs', 'api']);
    $url = "/factories/{$factory->uuid}/rooms/{$room->ref()}/messages";
    $stored = fn () => Storage::disk('local')->allFiles('factory/images');

    // Not a picture, too many, or nothing at all: refused, and nothing is kept or posted.
    Queue::fake([ReplyToConversation::class]);
    $this->actingAs($owner)->post($url, ['text' => '@all look', 'images' => [UploadedFile::fake()->createWithContent('x.png', 'just some text')]])->assertSessionHasErrors('room');
    $this->actingAs($owner)->post($url, ['text' => '@all look', 'images' => array_fill(0, 5, pictureFile())])->assertSessionHasErrors('images');
    $this->actingAs($owner)->post($url, ['text' => ''])->assertSessionHasErrors('room');
    expect($stored())->toBe([])->and($room->messages()->count())->toBe(0);
    Queue::assertNothingPushed();

    // A picture alone is a message. Docs' model may see it and gets the file. API's model cannot, so it is told instead.
    $this->actingAs($owner)->post($url, ['text' => '@all', 'images' => [pictureFile('screen.png')]])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/{$room->ref()}/messages", ['images' => [pictureFile('second.png')]])->assertSessionHasNoErrors();
    $files = $stored();
    expect($files)->toHaveCount(2)->and($room->messages()->latest('id')->first()->text)->toBe('Here is the attached picture.');
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => $job->conversationId === placeIn($room, $docs)->id && count($job->images) === 1 && in_array($job->images[0], $files, true) && str_contains($job->message, '<pictures>1 attached, given to you'));
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => $job->conversationId === placeIn($room, $api)->id && $job->images === [] && str_contains($job->message, 'Your model cannot see pictures'));
    expect($factory->events()->where('kind', 'team.message')->latest('id')->value('summary'))->toContain('+1 picture');

    // The thread shows each picture through the factory's image route.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?open={$room->ref()}")->assertInertia(fn (Assert $page) => $page
        ->where('room.messages.0.images.0.url', route('factory.images.show', ['factory' => $factory->uuid, 'image' => basename($room->messages()->orderBy('id')->first()->pictures()[0])]))
        ->has('room.messages.0.images', 1));
});

test('a person starts a conversation from the list: with the members they pick, or with the lead when they pick nobody', function () {
    $owner = User::factory()->create();
    [$factory, $docs, $api, $mine] = roomTeam($owner);
    FactoryAgent::fake(fn () => 'ok');

    // Nobody picked: it is a conversation with the lead, and the page opens on it with the person's chat still beside it.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms", ['text' => 'What should we do first?', 'conversation' => $mine->id])
        ->assertRedirect("/factories/{$factory->uuid}?open=C-1&conversation={$mine->id}");
    $first = $factory->rooms()->where('number', 1)->firstOrFail();
    expect($first->title)->toBe('What should we do first?')
        ->and($first->members()->pluck('agent_id')->all())->toBe([$factory->lead()->id])
        ->and($first->messages()->first()->recipients())->toBe(['lead'])
        ->and(heard(placeIn($first, $factory->lead())))->not->toBe([]);

    // A member picked: that member is asked, and the lead is in the conversation without being given a turn for it.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms", ['text' => 'Document the API.', 'to' => ['docs'], 'title' => 'Docs pass'])->assertRedirect();
    $second = $factory->rooms()->where('number', 2)->firstOrFail();
    expect($second->title)->toBe('Docs pass')
        ->and($second->members()->pluck('agent_id')->sort()->values()->all())->toBe(collect([$factory->lead()->id, $docs->id])->sort()->values()->all())
        ->and($second->messages()->first()->recipients())->toBe(['docs'])
        ->and(heard(placeIn($second, $docs)))->not->toBe([])
        ->and(placeIn($second, $api))->toBeNull();

    // An unknown member and a stranger to the project are refused.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms", ['text' => 'x', 'to' => ['nobody']])->assertSessionHasErrors('room');
    $this->actingAs(User::factory()->create())->post("/factories/{$factory->uuid}/rooms", ['text' => 'x'])->assertNotFound();
    expect($factory->rooms()->count())->toBe(2);

    // Only people picked, no message: it opens empty and named after them. The first message names it and goes to them, not to the lead.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms", ['to' => ['docs', 'api']])->assertRedirect("/factories/{$factory->uuid}?open=C-3");
    $third = $factory->rooms()->where('number', 3)->firstOrFail();
    expect($third->title)->toBe('Chat with Docs, API')->and($third->messages()->count())->toBe(0)->and($third->members()->count())->toBe(3);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-3/messages", ['text' => 'Where are we on the release?'])->assertRedirect();
    expect($third->fresh()->title)->toBe('Where are we on the release?')
        ->and($third->messages()->first()->recipients())->toBe(['docs', 'api'])
        ->and(placeIn($third, $factory->lead()))->toBeNull();
});

test('more of the team is brought into a conversation after it started: by adding them, or by naming them in a message', function () {
    $owner = User::factory()->create();
    [$factory, $docs, $api] = roomTeam($owner);
    FactoryAgent::fake(fn () => 'ok');
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms", ['text' => 'Plan the release.'])->assertRedirect();
    $room = $factory->rooms()->firstOrFail();
    $in = fn () => Agent::query()->whereIn('id', $room->members()->pluck('agent_id'))->pluck('handle')->sort()->values()->all();
    expect($in())->toBe(['lead']);

    // Added by hand: in the conversation, with no turn until a message names them. Adding twice changes nothing.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/members", ['handles' => ['docs']])->assertRedirect();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/members", ['handles' => ['docs']])->assertRedirect();
    expect($in())->toBe(['docs', 'lead'])->and($room->members()->count())->toBe(2)->and(placeIn($room, $docs))->toBeNull();

    // Named in a message: brought in and asked in one go.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/messages", ['text' => '@api which endpoints change?'])->assertRedirect();
    expect($in())->toBe(['api', 'docs', 'lead'])
        ->and($room->messages()->latest('id')->first()->recipients())->toBe(['api'])
        ->and(heard(placeIn($room, $api)))->not->toBe([]);

    // The lead adds members the same way, in the conversation that is going. No new conversation is started for it.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms", ['text' => 'Checkin'])->assertRedirect();
    $second = $factory->rooms()->where('number', 2)->firstOrFail();
    callTool('team_send', $factory->lead(), ['conversation' => 'C-2', 'to' => ['docs', 'api'], 'text' => 'Joining you both in. Where are you?'], placeIn($second, $factory->lead()), $owner);
    expect(Agent::query()->whereIn('id', $second->members()->pluck('agent_id'))->pluck('handle')->sort()->values()->all())->toBe(['api', 'docs', 'lead'])
        ->and($factory->rooms()->count())->toBe(2)
        ->and(heard(placeIn($second, $docs)))->not->toBe([])
        ->and(callTool('team_send', $docs, ['conversation' => 'C-2', 'to' => ['nobody-here'], 'text' => 'x'], placeIn($second, $docs), $owner))->toHaveKey('error');

    // A member is taken out again and stops being in it. The lead always stays.
    $this->actingAs($owner)->delete("/factories/{$factory->uuid}/rooms/C-1/members/docs")->assertRedirect();
    expect($in())->toBe(['api', 'lead']);
    $this->actingAs($owner)->delete("/factories/{$factory->uuid}/rooms/C-1/members/lead")->assertSessionHasErrors('room');
    $this->actingAs($owner)->delete("/factories/{$factory->uuid}/rooms/C-1/members/docs")->assertSessionHasErrors('room');
    expect($in())->toBe(['api', 'lead'])
        ->and(fn () => TeamRooms::for($factory)->dismiss(Actor::agent($api), $room, 'api'))->toThrow(Exception::class, 'Only the lead or a person');

    // An unknown handle is refused, and a member cannot bring others in.
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/members", ['handles' => ['nobody']])->assertSessionHasErrors('room');
    expect(fn () => TeamRooms::for($factory)->invite(Actor::agent($docs), $room, ['api']))->toThrow(Exception::class, 'Only the lead or a person');
});

test('the lead archives, reopens and renames a team conversation with its tool, and a member is refused', function () {
    $owner = User::factory()->create();
    [$factory, $docs, , $mine] = roomTeam($owner);
    $lead = $factory->lead();
    FactoryAgent::fake(fn () => 'ok');
    callTool('team_send', $lead, ['title' => 'Ping', 'to' => ['docs'], 'text' => 'Up?'], $mine, $owner);
    $room = $factory->rooms()->firstOrFail();

    // A new factory gives the tool to its lead only.
    expect($lead->tools()->pluck('name')->all())->toContain('update_team_conversation')
        ->and($docs->tools()->pluck('name')->all())->not->toContain('update_team_conversation');

    expect(callTool('update_team_conversation', $lead, ['conversation' => 'C-1', 'status' => 'archived'], $mine, $owner))->toMatchArray(['conversation' => 'C-1', 'status' => 'archived'])
        ->and($room->fresh()->status)->toBe('archived')
        ->and($factory->events()->where('kind', 'team.conversation')->latest('id')->value('summary'))->toBe('C-1 is now archived');
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->has('rooms', 0));

    callTool('update_team_conversation', $lead, ['conversation' => 'c-1', 'status' => 'open', 'title' => 'Team ping'], $mine, $owner);
    expect($room->fresh()->only(['title', 'status']))->toBe(['title' => 'Team ping', 'status' => 'open']);

    // Refusals: a member even when a person switched the tool on for it, an unknown conversation, an unknown status, nothing to change.
    $docs->tools()->attach($lead->tools()->where('name', 'update_team_conversation')->value('factory_tools.id'), ['enabled' => true]);
    expect(callTool('update_team_conversation', $docs, ['conversation' => 'C-1', 'status' => 'archived'], placeIn($room, $docs), $owner)['error'])->toContain('Only the lead or a person')
        ->and(callTool('update_team_conversation', $lead, ['conversation' => 'C-9', 'status' => 'closed'], $mine, $owner)['error'])->toContain('No team conversation')
        ->and(callTool('update_team_conversation', $lead, ['conversation' => 'C-1', 'status' => 'deleted'], $mine, $owner))->toHaveKey('error')
        ->and(callTool('update_team_conversation', $lead, ['conversation' => 'C-1'], $mine, $owner)['error'])->toContain('Say what to change')
        ->and($room->fresh()->status)->toBe('open');
});

test('a conversation is renamed, closed and archived by an owner, and a new message brings it back', function () {
    $owner = User::factory()->create();
    [$factory, $docs, , $mine] = roomTeam($owner);
    $colleague = User::factory()->create();
    grant($factory->project, $colleague, 'member');
    FactoryAgent::fake(fn () => 'ok');
    callTool('team_send', $factory->lead(), ['title' => 'Ping', 'to' => ['docs'], 'text' => 'Up?'], $mine, $owner);
    $room = $factory->rooms()->firstOrFail();

    $this->actingAs($colleague)->patch("/factories/{$factory->uuid}/rooms/C-1", ['status' => 'archived'])->assertForbidden();
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/rooms/C-1", ['title' => 'Team ping', 'status' => 'archived'])->assertRedirect();
    expect($room->fresh()->only(['title', 'status']))->toBe(['title' => 'Team ping', 'status' => 'archived']);

    // Archived leaves the lead's list and stays in Settings.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->has('rooms', 0));
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('rooms.0.status', 'archived')->assertJsonPath('rooms.0.group', false)
        ->assertJsonPath('conversation_prompt.custom', false)->assertJsonPath('conversation_prompt.template', 'resources/prompts/team/conversation.md')->assertJsonPath('collaboration.name', $owner->name);

    callTool('team_send', $docs, ['conversation' => 'C-1', 'to' => ['lead'], 'text' => 'Up.'], placeIn($room, $docs), $owner);
    expect($room->fresh()->status)->toBe('open')
        ->and(fn () => TeamRooms::for($factory)->update(Actor::agent($docs), $room, ['status' => 'closed']))->toThrow(Exception::class, 'Only the lead or a person');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/conversation-prompt", ['text' => 'Be brief.'])->assertRedirect();
    $this->actingAs($colleague)->patch("/factories/{$factory->uuid}/conversation-prompt", ['text' => 'x'])->assertForbidden();
    expect($docs->conversationRules())->toStartWith('Be brief.');
});

test('a message is refused for an unknown handle, a stranger to the conversation, nobody to read it, a subagent and past the hourly limit', function () {
    FactoryAgent::fake(fn () => 'ok');
    $owner = User::factory()->create();
    [$factory, $docs, $api, $mine] = roomTeam($owner);
    $lead = $factory->lead();
    $error = fn (Agent $from, array $input, ?Conversation $in = null) => callTool('team_send', $from, $input, $in ?? $mine, $owner)['error'];

    expect($error($lead, ['to' => ['nobody'], 'text' => 'x']))->toContain('No team member is called nobody', 'lead, docs, api')
        ->and($error($lead, ['to' => ['lead'], 'text' => 'x']))->toContain('Say who the conversation is with')
        ->and($error($lead, ['conversation' => 'C-9', 'to' => ['docs'], 'text' => 'x']))->toContain('No team conversation is called "C-9"')
        ->and(callTool('team_send', $lead, ['to' => ['docs'], 'text' => 'x'])['error'])->toContain('only be messaged from a conversation or a run')
        ->and($factory->rooms()->count())->toBe(0);

    // Two members talk directly. The lead is in it without being asked, and the third member is not.
    callTool('team_send', $docs, ['title' => 'Token', 'to' => ['api'], 'text' => 'Do routes need a token?'], FactoryOperations::for($factory)->conversationStart(Actor::human($owner), $docs), $owner);
    $room = $factory->rooms()->firstOrFail();
    $third = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'QA', 'lane' => 'Tests.']);
    expect(Agent::query()->whereIn('id', $room->members()->pluck('agent_id'))->pluck('handle')->all())->toEqualCanonicalizing(['lead', 'docs', 'api'])
        ->and(placeIn($room, $lead))->toBeNull()
        ->and($error($third, ['conversation' => 'C-1', 'to' => ['docs'], 'text' => 'x']))->toContain('You are not in C-1')
        ->and($error($docs, ['conversation' => 'C-1', 'to' => ['qa'], 'text' => 'x']))->toContain('qa is not in C-1')
        ->and($error($docs, ['conversation' => 'C-1', 'to' => ['docs'], 'text' => 'x']))->toContain('Say who must read this now')
        ->and(callTool('team_read', $third, ['conversation' => 'C-1'])['error'])->toBe('You are not in C-1.')
        ->and(callTool('team_read', $third, [])['conversations'])->toBe([]);

    config(['factory.team.max_messages_per_hour' => 1]);
    expect($error($api, ['conversation' => 'C-1', 'to' => ['docs'], 'text' => 'Yes.']))->toContain('1 messages per hour')
        ->and($room->messages()->count())->toBe(1);
});

test('a member that is still answering gets the messages later, all in one turn', function () {
    $owner = User::factory()->create();
    [$factory, $docs, , $mine] = roomTeam($owner);
    FactoryAgent::fake(['First.']);
    callTool('team_send', $factory->lead(), ['title' => 'Ping', 'to' => ['docs'], 'text' => 'One.'], $mine, $owner);
    $room = $factory->rooms()->firstOrFail();
    $place = placeIn($room, $docs);

    $place->update(['turn_status' => 'thinking']);
    callTool('team_send', $factory->lead(), ['conversation' => 'C-1', 'to' => ['docs'], 'text' => 'Two.'], $mine, $owner);
    callTool('team_send', $factory->lead(), ['conversation' => 'C-1', 'to' => ['docs'], 'text' => 'Three.'], $mine, $owner);
    expect(TeamRooms::for($factory)->deliver($room, $docs))->toBe('busy')->and(heard($place))->toHaveCount(1);

    $place->update(['turn_status' => 'idle']);
    FactoryAgent::fake(['Both read.']);
    expect(TeamRooms::for($factory)->deliver($room, $docs))->toBe('sent')
        ->and(heard($place)[1])->toContain('Two.', 'Three.')->not->toContain('One.')
        ->and(TeamRooms::for($factory)->deliver($room, $docs))->toBe('nothing');

    // Deleting the factory takes its conversations with it.
    $this->actingAs($owner)->delete("/factories/{$factory->uuid}")->assertRedirect();
    expect(Room::query()->count())->toBe(0)->and(DB::table('factory_room_messages')->count())->toBe(0);
});

test('a message carries the tools its sender really called before sending it, and a failed turn is told to the conversation', function () {
    $owner = User::factory()->create();
    [$factory, $docs, , $mine] = roomTeam($owner);
    $lead = $factory->lead();
    FactoryAgent::fake(['ok']);
    callTool('team_send', $lead, ['title' => 'Routes', 'to' => ['docs'], 'text' => 'Count the routes.'], $mine, $owner);
    $room = $factory->rooms()->firstOrFail();
    $place = placeIn($room, $docs);
    $call = fn (string $tool, string $status, array $input) => ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $docs->id, 'conversation_id' => $place->id, 'tool' => $tool, 'status' => $status, 'input' => $input]);

    // Calls from an earlier turn are left out. The ones made in this turn are counted from the record.
    $call('read_file', 'completed', ['path' => 'old/earlier.php']);
    $this->travel(1)->minutes();
    $place->update(['turn_status' => 'thinking']);
    $call('read_file', 'completed', ['files' => [['path' => 'routes/api.php'], ['path' => 'app/<b>Http</b>/Kernel.php']]]);
    $call('search_files', 'failed', ['pattern' => '[']);
    FactoryAgent::fake(['Docs counted 12.']);
    callTool('team_send', $docs, ['conversation' => 'C-1', 'text' => 'There are 12.'], $place, $owner);

    expect($room->messages()->orderByDesc('id')->first()->work)->toBe('Tool calls before this message, from the record: read_file 1, search_files 1 (1 failed). Files read: routes/api.php, app/bHttp/b/Kernel.php')
        ->and(heard($mine)[0])->toContain("There are 12.\n<work>Tool calls before this message, from the record: read_file 1, search_files 1 (1 failed).")->not->toContain('old/earlier.php')
        ->and($lead->teamRules())->toContain('work line')
        // Only a member's message says what it did: the lead and people do not read the project for the team.
        ->and($room->messages()->orderBy('id')->first()->work)->toBeNull();

    // A member whose turn fails says so in the conversation, to the lead.
    $place->update(['turn_status' => 'thinking']);
    $turn = 0;
    FactoryAgent::fake(function () use (&$turn) {
        return ++$turn === 1 ? throw new RuntimeException('The model is not loaded.') : 'Docs could not answer.';
    });
    (new ReplyToConversation($place->id, $owner->id, 'Again.'))->handle(app(AgentRuntimeRegistry::class));
    expect($room->messages()->orderByDesc('id')->first()->only(['author', 'text']))->toBe(['author' => 'Docs (could not answer)', 'text' => 'I could not answer: The model is not loaded.'])
        ->and(heard($mine))->toHaveCount(2);
});

test('how many lines of a message the chat shows is a setting of the agent', function () {
    $owner = User::factory()->create();
    [$factory, $docs] = roomTeam($owner);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=docs")->assertInertia(fn (Assert $page) => $page->where('agent.chat_lines', 0));
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['context' => ['chat_lines' => 6]])->assertRedirect();
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['context' => ['chat_lines' => 999]])->assertSessionHasErrors('context.chat_lines');

    // It is that agent's own setting: the lead's chat is unchanged, and the agent can change its own with its settings tool.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=docs")->assertInertia(fn (Assert $page) => $page->where('agent.chat_lines', 6));
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('settings.agent.context.chat_lines', 6);
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=lead")->assertInertia(fn (Assert $page) => $page->where('agent.chat_lines', 0));
    expect(callTool('update_settings', $docs, ['chat_lines' => 12]))->not->toHaveKey('error')
        ->and(FactoryOperations::for($factory)->agentSettings($docs->fresh())['chat_lines'])->toBe(12);

    // One line is the shortest: each message shows only its first line until "Show all".
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=docs")->assertOk();
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['context' => ['chat_lines' => 1]])->assertRedirect();
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=docs")->assertInertia(fn (Assert $page) => $page->where('agent.chat_lines', 1));
});

test('an agent sets its own one-line status, which the team card and the team list show', function () {
    $owner = User::factory()->create();
    [$factory, $docs] = roomTeam($owner);
    $lead = $factory->lead();

    expect($docs->tools()->pluck('name')->all())->toContain('team_status')
        ->and(callTool('team_status', $lead, ['state' => 'waiting', 'text' => "Asked the team\nfor **their** lanes"]))->toBe(['state' => 'waiting', 'text' => 'Asked the team for their lanes'])
        ->and(callTool('team_status', $docs, ['state' => 'needs-person']))->toBe(['state' => 'needs-person', 'text' => null])
        ->and(callTool('team_status', $docs, ['state' => 'busy'])['error'])->toContain('Invalid arguments')
        ->and($factory->events()->where('kind', 'team.status')->count())->toBe(2);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('team.0.status.state', 'waiting')->where('team.0.status.text', 'Asked the team for their lanes')->has('team.0.status.at')
        ->where('team.1.status.state', 'needs-person')->where('team.1.status.text', null)->where('team.2.status', null));

    $listed = collect(callTool('list_team', $lead, [])['team'])->keyBy('handle');
    expect($listed['lead']['says']['state'])->toBe('waiting')->and($listed['docs']['says']['state'])->toBe('needs-person')->and($listed['api']['says'])->toBeNull()
        ->and($lead->teamRules())->toContain('team_status')->and($docs->teamRules())->toContain('team_status');
});

test('a member\'s name in a team conversation opens that member with the conversation still open', function () {
    $owner = User::factory()->create();
    [$factory, , , $mine] = roomTeam($owner);
    FactoryAgent::fake(['ok']);
    expect(callTool('team_send', $factory->lead(), ['to' => ['docs'], 'title' => 'Docs plan', 'text' => 'Write the plan.'], $mine, $owner))->not->toHaveKey('error');

    // The link the name points at: the member in the agent pane, the room in the focus pane, and the author's handle to build it.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=docs&open=C-1")->assertInertia(fn (Assert $page) => $page
        ->where('agent.handle', 'docs')->where('room.ref', 'C-1')->where('room.messages.0.handle', 'lead')
        ->where('room.members.1.handle', 'docs'));

    // A handle that is not on the team leaves the lead in the agent pane.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=nobody&open=C-1")->assertInertia(fn (Assert $page) => $page->where('agent.handle', 'lead'));
});
