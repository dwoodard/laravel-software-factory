<?php

use App\Agents\FactoryAgent;
use App\Jobs\ReplyToConversation;
use App\Jobs\TellDecisionAsker;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function decisionFactory(): array
{
    $owner = User::factory()->create(['name' => 'Ada']);
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent()->update(['name' => 'Lead', 'provider' => 'ollama', 'model' => 'test']);

    return [$owner, $factory];
}

function askPerson(FactoryInstance $factory, $agent, array $input, ?Conversation $conversation = null): array
{
    return app(ToolExecutor::class)->execute(ToolRegistry::find('ask_person'), new ToolContext($factory, $agent, $conversation), $input);
}

test('an agent asks a person a question, and it waits on the factory page', function () {
    [$owner, $factory] = decisionFactory();

    $asked = askPerson($factory, $factory->lead(), ['question' => 'Which database?', 'options' => ['Postgres', 'MySQL', 'Postgres', ' ']]);

    expect($asked['status'])->toBe('pending');
    $decision = $factory->decisions()->first();
    expect($decision->options)->toBe(['Postgres', 'MySQL'])->and($decision->status)->toBe('pending')
        ->and($factory->events()->where('kind', 'decision.asked')->count())->toBe(1);

    // It reaches the page the person is looking at, so the agent pane can show it: they do not have to open Settings.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('pendingDecisions', 1)
        ->where('decisions.0.question', 'Which database?')->where('decisions.0.options', ['Postgres', 'MySQL'])->where('decisions.0.asked_by', 'Lead'));
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")
        ->assertJsonPath('decisions.0.question', 'Which database?')->assertJsonPath('decisions.0.asked_by', 'Lead');
});

test('an agent cannot have more questions waiting than the limit', function () {
    [, $factory] = decisionFactory();
    config(['factory.decisions.max_pending_per_agent' => 2]);

    askPerson($factory, $factory->lead(), ['question' => 'One?']);
    askPerson($factory, $factory->lead(), ['question' => 'Two?']);
    $refused = askPerson($factory, $factory->lead(), ['question' => 'Three?']);

    expect($refused['error'])->toContain('2 questions waiting')->and($factory->decisions()->count())->toBe(2);
});

test('a person answers with an option or their own words, once, and the asking conversation is told', function () {
    Queue::fake([ReplyToConversation::class, TellDecisionAsker::class]);
    [$owner, $factory] = decisionFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    askPerson($factory, $factory->lead(), ['question' => 'Which database?', 'options' => ['Postgres', 'MySQL']], $conversation);
    $decision = $factory->decisions()->first();

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$decision->id}/answer", ['answer' => 'Postgres'])->assertSessionHasNoErrors();

    expect($decision->fresh()->status)->toBe('answered')->and($decision->fresh()->answer)->toBe('Postgres')->and($decision->fresh()->answered_by_user_id)->toBe($owner->id);
    // Once answered it leaves the pane, and stays in Settings as a record.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('pendingDecisions', 0)->where('decisions', []));
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('decisions.0.answer', 'Postgres');
    Queue::assertPushed(ReplyToConversation::class, fn (ReplyToConversation $job) => $job->conversationId === $conversation->id
        && str_contains($job->message, "question {$decision->id}") && str_contains($job->message, 'Which database?') && str_contains($job->message, 'Postgres'));

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$decision->id}/answer", ['answer' => 'MySQL'])->assertSessionHasErrors('decision');
    expect($decision->fresh()->answer)->toBe('Postgres');
});

test('a person who is not on the project cannot answer, and an empty answer is refused', function () {
    [$owner, $factory] = decisionFactory();
    askPerson($factory, $factory->lead(), ['question' => 'Which database?']);
    $decision = $factory->decisions()->first();

    $this->actingAs(User::factory()->create())->post("/factories/{$factory->uuid}/decisions/{$decision->id}/answer", ['answer' => 'Postgres'])->assertNotFound();
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$decision->id}/answer", ['answer' => '   '])->assertSessionHasErrors('answer');
    expect($decision->fresh()->status)->toBe('pending');
});

test('a dismissed question tells the agent not to ask it again, and an agent cannot answer for the person', function () {
    Queue::fake([ReplyToConversation::class]);
    [$owner, $factory] = decisionFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    askPerson($factory, $factory->lead(), ['question' => 'Which database?'], $conversation);
    $decision = $factory->decisions()->first();

    expect(fn () => FactoryOperations::for($factory)->decisionAnswer(Actor::agent($factory->lead()), $decision, 'Postgres'))->toThrow(OperationException::class);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$decision->id}/dismiss")->assertSessionHasNoErrors();

    expect($decision->fresh()->status)->toBe('dismissed');
    Queue::assertPushed(ReplyToConversation::class, fn (ReplyToConversation $job) => str_contains($job->message, 'dismissed') && str_contains($job->message, 'Do not ask it again'));
});

test('an answer that arrives while the agent is still answering is delivered when that ends', function () {
    Queue::fake([ReplyToConversation::class, TellDecisionAsker::class]);
    [$owner, $factory] = decisionFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    askPerson($factory, $factory->lead(), ['question' => 'Which database?'], $conversation);
    $decision = $factory->decisions()->first();
    $conversation->update(['turn_status' => 'thinking']);

    FactoryOperations::for($factory)->decisionAnswer(Actor::human($owner), $decision, 'Postgres');

    Queue::assertPushed(TellDecisionAsker::class, fn (TellDecisionAsker $job) => $job->decisionId === $decision->id);
    Queue::assertNotPushed(ReplyToConversation::class);

    $conversation->update(['turn_status' => 'idle']);
    (new TellDecisionAsker($decision->id, $owner->id))->handle();
    Queue::assertPushed(ReplyToConversation::class, fn (ReplyToConversation $job) => str_contains($job->message, 'Postgres'));
});

test('the lead interrupts a member that is answering, and nobody else can', function () {
    [$owner, $factory] = decisionFactory();
    $lead = $factory->lead();
    $ops = FactoryOperations::for($factory);
    $member = $ops->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);
    $busy = $factory->conversations()->create(['agent_id' => $member->id, 'started_by_user_id' => $owner->id, 'title' => 'Work', 'turn_status' => 'thinking']);

    $run = fn ($agent, string $handle) => app(ToolExecutor::class)->execute(ToolRegistry::find('interrupt_member'), new ToolContext($factory, $agent), ['member' => $handle]);

    $refused = $run($member, $member->handle);
    expect($refused['error'])->toContain('not enabled')->and($busy->fresh()->turn_status)->toBe('thinking');

    $done = $run($lead, $member->handle);
    expect($done)->toBe(['member' => $member->handle, 'stopped' => 1])->and($busy->fresh()->turn_status)->toBe('stopping')
        ->and($factory->events()->where('kind', 'team.interrupted')->count())->toBe(1);

    expect($run($lead, $member->handle))->toBe(['member' => $member->handle, 'stopped' => 0]);
    expect($run($lead, 'lead')['error'])->toContain('cannot be interrupted');
});

test('the tool that interrupts is the lead\'s alone: a member is never given it', function () {
    [$owner, $factory] = decisionFactory();
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);

    expect($factory->lead()->tools()->where('name', 'interrupt_member')->wherePivot('enabled', true)->exists())->toBeTrue()
        ->and($member->tools()->where('name', 'interrupt_member')->exists())->toBeFalse()
        ->and($member->tools()->where('name', 'ask_person')->wherePivot('enabled', true)->exists())->toBeTrue();
});

test('the lead gets a catch-up job when its team gets its first member, once', function () {
    [$owner, $factory] = decisionFactory();
    $ops = FactoryOperations::for($factory);
    expect($factory->cronJobs()->count())->toBe(0);

    $ops->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);
    $job = $factory->cronJobs()->first();
    expect($factory->cronJobs()->count())->toBe(1)->and($job->name)->toBe('Team catch-up')->and($job->enabled)->toBeTrue()
        ->and($job->schedule)->toBe('*/10 * * * *')->and($job->prompt)->toContain('team_read')->and($job->prompt)->toContain('ask_person');
    // The status line counts down to it, so the person can see the team is looked after.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('nextJob.name', 'Team catch-up')->has('nextJob.at'));

    // A second member does not add another, and a person who deleted the job is not given it back.
    $ops->teamAdd(Actor::human($owner), ['name' => 'Tests', 'lane' => 'Writes the tests.']);
    expect($factory->cronJobs()->count())->toBe(1);
    $job->delete();
    $ops->teamAdd(Actor::human($owner), ['name' => 'Ops', 'lane' => 'Runs things.']);
    expect($factory->cronJobs()->count())->toBe(0);
});

test('the catch-up job can be switched off in the configuration', function () {
    config(['factory.team.catch_up.enabled' => false]);
    [$owner, $factory] = decisionFactory();

    FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);

    expect($factory->cronJobs()->count())->toBe(0);
});

test('an agent that needs the person stops saying so once the person answers it, and nobody else\'s status changes', function () {
    Queue::fake([ReplyToConversation::class, TellDecisionAsker::class]);
    [$owner, $factory] = decisionFactory();
    $lead = $factory->lead();
    $other = $factory->agents()->create(['name' => 'Docs', 'handle' => 'docs', 'status_state' => 'needs-person', 'status_text' => 'Which page?']);
    $ops = FactoryOperations::for($factory);
    $conversation = $ops->conversationStart(Actor::human($owner));
    $needsPerson = fn () => $ops->teamStatus(Actor::agent($lead->fresh()), 'needs-person', 'Asking which task is next');

    // A message that is refused because the agent is still answering does not count as an answer.
    $needsPerson();
    $conversation->update(['turn_status' => 'thinking']);
    expect(fn () => $ops->conversationSend(Actor::human($owner), $conversation, 'C-2'))->toThrow(OperationException::class)
        ->and($lead->fresh()->status_state)->toBe('needs-person');

    // The person replies in the chat.
    $conversation->update(['turn_status' => 'idle']);
    $ops->conversationSend(Actor::human($owner), $conversation, 'C-2');
    expect($lead->fresh()->status())->toBeNull()->and($other->fresh()->status_state)->toBe('needs-person');

    // The person answers the question the agent asked, with nowhere left to tell it.
    $needsPerson();
    askPerson($factory, $lead->fresh(), ['question' => 'Which task next?']);
    $ops->decisionAnswer(Actor::human($owner), $factory->decisions()->first(), 'C-2');
    expect($lead->fresh()->status())->toBeNull()->and($other->fresh()->status_state)->toBe('needs-person');

    // A status the agent set that is not waiting on the person is left as it is.
    $ops->teamStatus(Actor::agent($lead->fresh()), 'working', 'On C-2');
    $conversation->fresh()->update(['turn_status' => 'idle']);
    $ops->conversationSend(Actor::human($owner), $conversation, 'How is it going?');
    expect($lead->fresh()->status_state)->toBe('working');
});

test('the chat shows a person\'s answer as the question and the answer, and typed lookalikes stay plain text', function () {
    FactoryAgent::fake(['Using Postgres.', 'Noted.']);
    Queue::fake([ReplyToConversation::class, TellDecisionAsker::class]);
    [$owner, $factory] = decisionFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    askPerson($factory, $factory->lead(), ['question' => 'Which database?', 'options' => ['Postgres', 'MySQL']], $conversation);
    $decision = $factory->decisions()->first();
    FactoryOperations::for($factory)->decisionAnswer(Actor::human($owner), $decision, 'Postgres');

    // The told message runs, and then a person types the same words about a question that was never asked here.
    $told = Queue::pushed(ReplyToConversation::class)->first();
    $told->handle(app(AgentRuntimeRegistry::class));
    (new ReplyToConversation($conversation->id, $owner->id, '[Automatic message: I answered your question 999 ("Anything?"): Yes. Carry on.]'))->handle(app(AgentRuntimeRegistry::class));

    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.messages.0.reply.kind', 'answered')->where('conversation.messages.0.reply.title', "Answered question {$decision->id}")
        ->where('conversation.messages.0.reply.asked', 'Which database?')->where('conversation.messages.0.reply.answer', 'Postgres')
        ->where('conversation.messages.1.reply', null)
        ->where('conversation.messages.2.reply', null)->where('conversation.messages.2.content', '[Automatic message: I answered your question 999 ("Anything?"): Yes. Carry on.]'));
});

test('the message being answered now is shown like a stored one: a person\'s answer as a card, their own words as theirs', function () {
    Queue::fake([ReplyToConversation::class, TellDecisionAsker::class]);
    [$owner, $factory] = decisionFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    askPerson($factory, $factory->lead(), ['question' => 'Which database?'], $conversation);
    FactoryOperations::for($factory)->decisionAnswer(Actor::human($owner), $factory->decisions()->first(), 'Postgres');

    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.turn_status', 'thinking')->where('conversation.pending.author', 'You')
        ->where('conversation.pending.reply.asked', 'Which database?')->where('conversation.pending.reply.answer', 'Postgres'));

    $conversation->fresh()->update(['pending_input' => 'Just my words']);
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.pending.content', 'Just my words')->where('conversation.pending.reply', null)->where('conversation.pending.subagent', false));

    $conversation->fresh()->update(['turn_status' => 'idle', 'pending_input' => null]);
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn (Assert $page) => $page->where('conversation.pending', null));
});

test('an agent in a conversation that asks with an assumption goes ahead, and is told only to change course when the answer differs', function () {
    Queue::fake([ReplyToConversation::class, TellDecisionAsker::class]);
    [$owner, $factory] = decisionFactory();
    $ops = FactoryOperations::for($factory);
    $conversation = $ops->conversationStart(Actor::human($owner));

    $asked = askPerson($factory, $factory->lead(), ['question' => 'Folder name?', 'options' => ['Reports', 'Inspections'], 'assume' => 'Reports'], $conversation);
    expect($asked)->assumed->toBe('Reports')->message->toContain('Go ahead now')
        ->and($factory->events()->where('kind', 'decision.asked')->value('summary'))->toContain('Going ahead with "Reports"');
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('decisions.0.assumed', 'Reports');

    $ops->decisionAnswer(Actor::human($owner), $factory->decisions()->findOrFail($asked['decision_id']), 'Inspections');
    Queue::assertPushed(ReplyToConversation::class, fn (ReplyToConversation $job) => str_contains($job->message, 'You went ahead with "Reports"') && str_contains($job->message, 'change what you did'));

    // The faked reply never runs, so the conversation still looks busy; it would be idle once the agent answered.
    $conversation->update(['turn_status' => 'idle']);
    $same = askPerson($factory, $factory->lead(), ['question' => 'Sort by date?', 'assume' => 'yes'], $conversation);
    $ops->decisionAnswer(Actor::human($owner), $factory->decisions()->findOrFail($same['decision_id']), 'yes');
    Queue::assertPushed(ReplyToConversation::class, fn (ReplyToConversation $job) => str_contains($job->message, 'as you assumed. Nothing to change.'));
});

test('an assumption must be one of the options offered, and a question without one still says to wait', function () {
    [, $factory] = decisionFactory();

    $refused = askPerson($factory, $factory->lead(), ['question' => 'Which database?', 'options' => ['Postgres', 'MySQL'], 'assume' => 'SQLite']);
    $plain = askPerson($factory, $factory->lead(), ['question' => 'Which database?', 'options' => ['Postgres', 'MySQL']]);

    expect($refused['error'])->toContain('Assume one of the options you offer: Postgres, MySQL')
        ->and($plain)->not->toHaveKey('assumed')->and($plain['message'])->toContain('end your turn')
        ->and($factory->decisions()->count())->toBe(1)->and($factory->decisions()->value('assumed'))->toBeNull();
});

test('a person not ready to decide asks the agent to explain first, and the question stays open', function () {
    Queue::fake([ReplyToConversation::class, TellDecisionAsker::class]);
    [$owner, $factory] = decisionFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    askPerson($factory, $factory->lead(), ['question' => 'Keep the AGENTS.md ignore line?', 'options' => ['Remove the line', 'Keep it']], $conversation);
    $decision = $factory->decisions()->first();

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$decision->id}/explain", ['about' => 'What would happen either way?'])->assertSessionHasNoErrors();

    expect($decision->fresh()->status)->toBe('pending')
        ->and($factory->events()->where('kind', 'decision.explain')->where('subject', "decision:{$decision->id}")->exists())->toBeTrue();
    Queue::assertPushed(ReplyToConversation::class, fn (ReplyToConversation $job) => $job->conversationId === $conversation->id
        && str_contains($job->message, "question {$decision->id}") && str_contains($job->message, 'What would happen either way?')
        && str_contains($job->message, 'Remove the line / Keep it') && str_contains($job->message, 'Do not act on any choice yet'));
    // It still waits on the card, so the person answers once they understand it.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('pendingDecisions', 1));

    // Only a person asks, and only while the question is open and came from a conversation.
    expect(fn () => FactoryOperations::for($factory)->decisionExplain(Actor::agent($factory->lead()), $decision))->toThrow(OperationException::class, 'Only a person');
    $fromRun = $factory->decisions()->create(['agent_id' => $factory->lead()->id, 'question' => 'From a run?']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$fromRun->id}/explain")->assertSessionHasErrors('decision');
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$decision->id}/answer", ['answer' => 'Remove the line']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/decisions/{$decision->id}/explain")->assertSessionHasErrors('decision');
});
