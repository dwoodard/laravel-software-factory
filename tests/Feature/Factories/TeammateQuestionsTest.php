<?php

use App\Agents\FactoryAgent;
use App\Jobs\ReplyToConversation;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Models\ConversationMessage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A lead, the members "docs" and "api", and the lead's conversation with a person. */
function askingTeam(User $owner): array
{
    $factory = teamFactory($owner);
    $ops = FactoryOperations::for($factory);
    $docs = $ops->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);
    $api = $ops->teamAdd(Actor::human($owner), ['name' => 'API', 'lane' => 'Owns the HTTP API.']);

    return [$factory, $docs, $api, $ops->conversationStart(Actor::human($owner))];
}

function said(Conversation $conversation, string $role): array
{
    return ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', $role)->orderBy('created_at')->orderBy('id')->pluck('content')->all();
}

test('a member has the tool to ask a teammate and is told who its teammates are, and the lead is not given it', function () {
    [$factory, $docs] = askingTeam(User::factory()->create());

    expect($docs->tools()->wherePivot('enabled', true)->pluck('name')->all())->toContain('ask_teammate')->not->toContain('message_team_member')
        ->and($factory->lead()->tools()->pluck('name')->all())->not->toContain('ask_teammate')
        ->and($docs->teamRules())->toContain("Your teammates:\n- api (API): Owns the HTTP API.", 'ask_teammate')->not->toContain('- docs (Docs)')
        ->and($factory->lead()->teamRules())->toContain('Members can ask each other');

    // A member without the tool is not told about it.
    $docs->tools()->updateExistingPivot($docs->tools()->where('name', 'ask_teammate')->value('factory_tools.id'), ['enabled' => false]);
    expect($docs->teamRules())->not->toContain('ask_teammate');
});

test('a member asks a teammate, carries on with the answer, and its result goes to the lead', function () {
    $owner = User::factory()->create(['name' => 'Ada']);
    [$factory, $docs, $api, $mine] = askingTeam($owner);

    FactoryAgent::fake(['I will write it.', 'Docs is on it.']);
    callTool('message_team_member', $factory->lead(), ['member' => 'docs', 'message' => 'Document the API routes.'], $mine, $owner);
    $handoff = Conversation::query()->where('parent_conversation_id', $mine->id)->firstOrFail();

    // The teammate answers, the asker takes its next turn with that answer, and what it says then is reported to the lead.
    FactoryAgent::fake(['There are 12 routes.', 'Documented all 12 routes.', 'Docs documented 12 routes.']);
    $asked = callTool('ask_teammate', $docs, ['member' => 'api', 'message' => 'How many routes are there?'], $handoff, $owner);

    $question = Conversation::query()->where('parent_conversation_id', $handoff->id)->firstOrFail();
    expect($asked)->toMatchArray(['member' => 'api', 'conversation' => $question->id, 'status' => 'working'])
        ->and($question->agent_id)->toBe($api->id)
        ->and(said($question, 'user')[0])->toContain('Question from your teammate, Docs', 'How many routes are there?')
        ->and(said($question, 'assistant'))->toBe(['There are 12 routes.'])
        ->and(said($handoff, 'user')[1])->toContain('your teammate "api" answered', "<member_reply>\nThere are 12 routes.\n</member_reply>")->not->toContain('Report this to me')
        ->and(said($handoff, 'assistant'))->toBe(['I will write it.', 'Documented all 12 routes.'])
        ->and(said($mine, 'user')[1])->toContain('team member "docs" answered', "<member_reply>\nDocumented all 12 routes.\n</member_reply>")
        ->and(said($mine, 'assistant')[1])->toBe('Docs documented 12 routes.')
        ->and($factory->events()->where('kind', 'team.handoff')->count())->toBe(2);

    // Asking the same teammate again continues the conversation between the two.
    FactoryAgent::fake(['Yes, all need a token.', 'Noted the token.', 'Docs noted the token.']);
    expect(callTool('ask_teammate', $docs, ['member' => 'api', 'message' => 'Do they need a token?'], $handoff, $owner)['conversation'])->toBe($question->id)
        ->and(Conversation::query()->where('parent_conversation_id', $handoff->id)->count())->toBe(1);

    // Each side shows who the message came from, with a link to the conversation between the two.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$question->id}")->assertInertia(fn (Assert $page) => $page
        ->where('agent.handle', 'api')->where('conversation.messages.0.author', 'Docs (teammate)')->where('conversation.messages.0.content', 'How many routes are there?'));
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$handoff->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.messages.2.author', 'API')->where('conversation.messages.2.content', 'There are 12 routes.')->where('conversation.messages.2.handoff', $question->id));

    // The lead reads its own handoff to a member, never a question another member asked it.
    FactoryAgent::fake(['Fine.', 'ok', 'ok']);
    $this->travel(1)->minutes();
    callTool('ask_teammate', $api, ['member' => 'docs', 'message' => 'Is the page up?'], FactoryOperations::for($factory)->conversationStart(Actor::human($owner), $api), $owner);
    expect(callTool('read_member_conversation', $factory->lead(), ['member' => 'docs'])['conversation'])->toBe($handoff->id);
});

test('a member that asked a teammate in a turn does not report to the lead until the answer has arrived', function () {
    $owner = User::factory()->create();
    [$factory, $docs, , $mine] = askingTeam($owner);
    $handoff = $factory->conversations()->create(['agent_id' => $docs->id, 'parent_conversation_id' => $mine->id, 'started_by_user_id' => $owner->id, 'title' => 'Handoff', 'turn_status' => 'thinking']);
    $call = fn (string $tool, array $input = []) => ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $docs->id, 'conversation_id' => $handoff->id, 'tool' => $tool, 'status' => 'completed', 'input' => $input]);
    $call('read_file', ['path' => 'old/earlier.php']);

    FactoryAgent::fake([function () use ($call) {
        $call('read_file', ['path' => 'routes/api.php']);
        $call('ask_teammate');

        return 'I asked api for the route count.';
    }]);
    (new ReplyToConversation($handoff->id, $owner->id, 'Document the API routes.', [], true))->handle(app(AgentRuntimeRegistry::class));
    expect($handoff->fresh()->turn_status)->toBe('idle')->and(said($mine, 'user'))->toBe([]);

    // The turn that carries on is reported, with the work of the turn that waited and nothing from before it.
    $handoff->update(['turn_status' => 'thinking']);
    FactoryAgent::fake(['Documented.', 'Docs documented it.']);
    (new ReplyToConversation($handoff->id, $owner->id, 'The answer from api.', [], true))->handle(app(AgentRuntimeRegistry::class));
    expect(said($mine, 'user'))->toHaveCount(1)
        ->and(said($mine, 'user')[0])->toContain('read_file 1, ask_teammate 1', 'Files read: routes/api.php', "<member_reply>\nDocumented.\n</member_reply>")->not->toContain('old/earlier.php')
        ->and($handoff->fresh()->report_after_tool_call)->toBeNull();

    // A turn with no question in it is reported as before, with its own work only.
    $handoff->update(['turn_status' => 'thinking']);
    FactoryAgent::fake(['Checked again.', 'Docs checked again.']);
    (new ReplyToConversation($handoff->id, $owner->id, 'Check again.', [], true))->handle(app(AgentRuntimeRegistry::class));
    expect(said($mine, 'user'))->toHaveCount(2)->and(said($mine, 'user')[1])->toContain('No tool calls in this turn');
});

test('a question is refused for the lead, to the lead, to itself, to a member with no lane, in a chain, outside a conversation and past the hourly limit', function () {
    FactoryAgent::fake(fn () => 'ok');
    $owner = User::factory()->create();
    [$factory, $docs, $api, $mine] = askingTeam($owner);
    $ops = FactoryOperations::for($factory);
    $laneless = $ops->teamAdd(Actor::human($owner), ['name' => 'New']);
    $own = $ops->conversationStart(Actor::human($owner), $docs);
    $error = fn (Agent $from, string $to, ?Conversation $in) => callTool('ask_teammate', $from, ['member' => $to, 'message' => 'x'], $in, $in ? $owner : null)['error'];

    $factory->lead()->tools()->attach($docs->tools()->where('name', 'ask_teammate')->value('factory_tools.id'), ['enabled' => true]);

    expect($error($factory->lead(), 'docs', $mine))->toContain('Only a member asks a teammate')
        ->and($error($docs, 'lead', $own))->toContain('You cannot ask the lead')
        ->and($error($docs, 'docs', $own))->toContain('That is you')
        ->and($error($docs, 'new', $own))->toContain('has no lane yet')
        ->and($error($docs, 'api', $mine))->toContain('from your own conversation')
        ->and($error($docs, 'api', null))->toContain('only be asked from a conversation')
        ->and(Conversation::query()->whereNotNull('parent_conversation_id')->count())->toBe(0);

    // A member that is answering a teammate cannot pass the question on.
    callTool('ask_teammate', $docs, ['member' => 'api', 'message' => 'How many routes?'], $own, $owner);
    $question = Conversation::query()->where('parent_conversation_id', $own->id)->firstOrFail();
    $laneless->update(['lane' => 'Owns the rest.']);
    expect($error($api, 'new', $question))->toContain('You are answering a teammate here')
        ->and($error($api, 'docs', $question))->toContain('You are answering a teammate here');

    config(['factory.team.max_handoffs_per_hour' => 1]);
    expect($error($docs, 'api', $own))->toContain('1 handoffs per hour');
});
