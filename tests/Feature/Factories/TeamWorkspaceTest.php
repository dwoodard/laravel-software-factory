<?php

use App\Agents\FactoryAgent;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\Recovery;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Models\ConversationMessage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: User, 1: FactoryInstance} an owner and their factory, with its lead */
function workspaceFactory(): array
{
    $owner = User::factory()->create(['name' => 'Ada']);
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent()->update(['name' => 'Lead', 'provider' => 'ollama', 'model' => 'test']);

    return [$owner, $factory];
}

test('a person stops an answer: its tools are refused, nothing new is taken until it ends, and a stuck stop is settled', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();
    $ops = FactoryOperations::for($factory);
    $conversation = $ops->conversationStart(Actor::human($owner));
    $conversation->update(['turn_status' => 'thinking', 'pending_input' => 'Count the routes.']);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/stop")->assertRedirect();
    expect($conversation->fresh()->turn_status)->toBe('stopping')
        ->and($factory->events()->where('kind', 'conversation.stopped')->count())->toBe(1);

    $refused = app(ToolExecutor::class)->execute(ToolRegistry::find('list_pages'), new ToolContext($factory, $lead, $conversation, $owner), []);
    expect($refused['error'])->toContain('stopped this answer')
        ->and(ToolCall::query()->where('tool', 'list_pages')->value('status'))->toBe('denied');

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'Another one.'])->assertSessionHasErrors('message');
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('active', true)->where('conversation.turn_status', 'stopping'));

    // Stopping an answer that is not running changes nothing.
    $idle = $factory->conversations()->create(['agent_id' => $lead->id, 'started_by_user_id' => $owner->id, 'title' => 'Idle']);
    expect($ops->conversationStop(Actor::human($owner), $idle))->toBeFalse();

    // The worker died before the answer ended, so recovery lets the conversation go on.
    Conversation::query()->whereKey($conversation->id)->update(['updated_at' => now()->subHours(2)]);
    app(Recovery::class)->run();
    expect($conversation->fresh()->turn_status)->toBe('idle');
});

test('a starter opens a conversation and sends its first message in one step', function () {
    FactoryAgent::fake(['The team has one member.']);
    [$owner, $factory] = workspaceFactory();

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/conversations", ['message' => 'What can each member of the team do?'])->assertRedirect();

    $conversation = $factory->conversations()->sole();
    expect($conversation->title)->toBe('What can each member of the team do?')
        ->and(ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', 'assistant')->value('content'))->toBe('The team has one member.');
});

test('an agent is told the workspace hotkeys with its settings, and every page carries the same list', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();

    $settings = app(ToolExecutor::class)->execute(ToolRegistry::find('get_settings'), new ToolContext($factory, $lead), []);
    expect($settings['hotkeys']['H'])->toContain('theme')->and($settings['hotkeys'])->toHaveKey('`');

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('hotkeys', config('factory.hotkeys')));
});

test('a team card shows what the agent turns out: conversations for the lead, its own pages for a member', function () {
    [$owner, $factory] = workspaceFactory();
    $ops = FactoryOperations::for($factory);
    $member = $ops->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);
    $ops->conversationStart(Actor::human($owner))->update(['title' => 'Plan the release']);
    $made = $ops->pageCreate(Actor::agent($member), ['title' => 'API guide', 'html' => '<p>x</p>']);
    $ops->pageCreate(Actor::human($owner), ['title' => 'Notes', 'html' => '<p>y</p>']);
    $factory->cronJobs()->create(['name' => 'Nightly', 'schedule' => '0 3 * * *', 'prompt' => 'Check.']);
    $factory->cronJobs()->create(['name' => 'Off', 'schedule' => '0 4 * * *', 'prompt' => 'Check.', 'enabled' => false]);

    expect($made->agent_id)->toBe($member->id);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('team.0.role', 'lead')->where('team.0.crons', 1)->where('team.0.recent.0.label', 'Plan the release')->where('team.0.pages', 0)
        ->where('team.1.handle', 'docs')->where('team.1.crons', null)->where('team.1.pages', 1)->where('team.1.recent.0.label', 'API guide')->where('team.1.recent.0.page', $made->id)
        ->where('nextJob.name', 'Nightly')->has('nextJob.at'));
});
