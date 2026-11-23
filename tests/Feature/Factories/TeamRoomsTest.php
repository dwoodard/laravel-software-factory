<?php

use App\Agents\FactoryAgent;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Room;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\TeamRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    // The member that was not named reads what it missed the next time something is delivered to it.
    FactoryAgent::fake(['API is up too.']);
    callTool('team_send', $lead, ['conversation' => 'c-1', 'to' => ['api'], 'text' => 'And you?'], $mine, $owner);
    expect(heard(placeIn($room, $api))[1])->toContain('<message from="docs" to="lead">', 'Up and idle.', '<message from="lead" to="api">', 'And you?')->not->toContain('Are you up?');

    // The lead lists and reads the conversation, and sees nothing it has not read.
    expect(callTool('team_read', $lead, [])['conversations'][0])->toMatchArray(['conversation' => 'C-1', 'members' => ['lead', 'docs', 'api'], 'messages' => 3, 'unread' => 0])
        ->and(callTool('team_read', $api, ['conversation' => 'C-1'])['messages'][1])->toBe(['from' => 'docs', 'to' => ['lead'], 'text' => 'Up and idle.']);

    // In each agent's own chat the delivery is shown as the room's messages, with the room to open.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$mine->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.messages.0.author', 'C-1 Team ping')->where('conversation.messages.0.room', 'C-1')->where('conversation.messages.0.content', "**docs** to lead\n\nUp and idle."));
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

    FactoryAgent::fake(['Not mine.', 'Not mine.', 'Not mine.']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/rooms/C-1/messages", ['text' => 'Who owns the changelog?'])->assertRedirect();
    expect(heard(placeIn($room, $docs)))->toHaveCount(3)->and(heard(placeIn($room, $api)))->toHaveCount(2)->and(heard($mine))->toHaveCount(1)
        ->and(heard($mine)[0])->toContain('to="nobody by name"', 'Who owns the changelog?');

    // The page lists the conversation and shows the open one with who wrote what.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?open=C-1")->assertInertia(fn (Assert $page) => $page
        ->where('me', 'Dan')->has('rooms', 1)->where('rooms.0.ref', 'C-1')->where('rooms.0.group', true)->where('rooms.0.count', 5)->where('rooms.0.members.0.handle', 'lead')
        ->where('room.title', 'Routes')->has('room.messages', 5)
        ->where('room.messages.0.handle', 'lead')->where('room.messages.0.to', ['docs', 'api'])
        ->where('room.messages.1.author', 'Dan')->where('room.messages.1.role', 'person')->where('room.messages.1.to', ['docs']));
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
