<?php

use App\Agents\FactoryAgent;
use App\Jobs\TellApprovalAsker;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\AgentRuntimes\ClaudeCliRuntime;
use App\Services\AgentRuntimes\CliRuntime;
use App\Services\Compaction;
use App\Services\Cost;
use App\Services\CronRunner;
use App\Services\Recovery;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
    // The lead's catch-up job would be one more job here: it has its own test.
    config(['factory.team.catch_up.enabled' => false]);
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

test('a long conversation is summarized, and the agent is then given the summary and only the newer messages', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();
    $lead->update(['context' => ['window' => 2000, 'compact_at_pct' => 50, 'force_at_pct' => 80]]);
    $ops = FactoryOperations::for($factory);
    $conversation = $ops->conversationStart(Actor::human($owner));

    // Nothing to summarize in a conversation that has only its last exchange.
    FactoryAgent::fake(['Noted.']);
    $ops->conversationSend(Actor::human($owner), $conversation, 'The release is on Friday.');
    expect($ops->conversationCompact(Actor::human($owner), $conversation->fresh()))->toBeFalse();

    FactoryAgent::fake(['It ships from the main branch.', 'SUMMARY: release on Friday, ships from main.']);
    $ops->conversationSend(Actor::human($owner), $conversation->fresh(), 'Which branch does it ship from?');
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/compact")->assertSessionHasNoErrors();

    $compacted = $conversation->fresh();
    $first = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('id')->skip(1)->value('id');
    expect($compacted->summary)->toBe('SUMMARY: release on Friday, ships from main.')->and($compacted->compacted_through)->toBe($first)
        ->and($factory->events()->where('kind', 'conversation.compacted')->count())->toBe(1);

    // The next answer is asked with the summary in the prompt and without the summarized messages.
    FactoryAgent::fake(['Friday.']);
    $ops->conversationSend(Actor::human($owner), $compacted, 'Remind me of the day.');
    FactoryAgent::assertPrompted(fn ($prompt) => str_contains($prompt->agent->instructions(), 'SUMMARY: release on Friday')
        && collect($prompt->agent->messages())->every(fn ($m) => ! str_contains((string) $m->content, 'The release is on Friday.')));

    // A person still sees every message, with where the summary cut in.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn (Assert $page) => $page
        ->has('conversation.messages', 6)->where('conversation.compacted_through', $first)->where('context.compacted', true)->where('context.compaction', true));

    // Switched off, a full window no longer starts a summary.
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['context' => ['compaction' => false]])->assertSessionHasNoErrors();
    expect(Compaction::due($compacted->fresh(), $lead->fresh()))->toBeNull();
});

test('a conversation that fills its window is summarized before the next answer', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();
    $lead->update(['instructions' => 'Be brief.', 'context' => ['window' => 1024, 'compact_at_pct' => 20, 'force_at_pct' => 40]]);
    $ops = FactoryOperations::for($factory);
    $conversation = $ops->conversationStart(Actor::human($owner));

    FactoryAgent::fake([str_repeat('long answer ', 150)]);
    $ops->conversationSend(Actor::human($owner), $conversation, 'Tell me everything.');
    FactoryAgent::fake([str_repeat('more detail ', 150), 'BACKGROUND SUMMARY']);
    $ops->conversationSend(Actor::human($owner), $conversation->fresh(), 'And more.');

    // Past the first threshold after an answer, the summary was written in the background.
    expect($conversation->fresh()->summary)->toBe('BACKGROUND SUMMARY');

    FactoryAgent::fake([str_repeat('even more ', 200), 'FORCED SUMMARY', 'Short.', 'LATER SUMMARY']);
    $ops->conversationSend(Actor::human($owner), $conversation->fresh(), 'Go on.');
    $ops->conversationSend(Actor::human($owner), $conversation->fresh(), 'One more.');
    expect($conversation->fresh()->summary)->not->toBe('BACKGROUND SUMMARY')->and($conversation->fresh()->turn_status)->toBe('idle');
});

test('preferences are written down by a person or an agent, and every agent of the factory is told them', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/preferences", ['text' => 'Keep pages short.'])->assertSessionHasNoErrors();
    $made = app(ToolExecutor::class)->execute(ToolRegistry::find('create_user_preference'), new ToolContext($factory, $lead), ['text' => 'Dates as 2026-11-23.']);
    $read = app(ToolExecutor::class)->execute(ToolRegistry::find('read_user_preferences'), new ToolContext($factory, $lead), []);
    expect(array_column($read['preferences'], 'text'))->toBe(['Keep pages short.', 'Dates as 2026-11-23.'])->and($read['preferences'][1]['by'])->toBe('Lead');

    app(ToolExecutor::class)->execute(ToolRegistry::find('update_user_preference'), new ToolContext($factory, $lead), ['id' => $made['id'], 'text' => 'Dates in ISO form.']);
    expect((new FactoryAgent($member->fresh()))->instructions())->toContain('- Keep pages short.')->toContain('- Dates in ISO form.');

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings?m=docs")->assertOk()
        ->assertJsonCount(2, 'preferences')->assertJsonPath('prompt.0.key', 'custom')->assertJsonPath('prompt.1.key', 'team')->assertJsonPath('prompt.2.key', 'conversation')->assertJsonPath('prompt.3.key', 'preferences');

    app(ToolExecutor::class)->execute(ToolRegistry::find('delete_user_preference'), new ToolContext($factory, $lead), ['id' => $made['id']]);
    $first = FactoryOperations::for($factory)->preferences()->sole();
    $this->actingAs($owner)->delete("/factories/{$factory->uuid}/preferences/{$first->id}")->assertSessionHasNoErrors();
    expect(FactoryOperations::for($factory)->preferences())->toHaveCount(0)
        ->and((new FactoryAgent($member->fresh()))->instructions())->not->toContain('like things done');

    // A colleague who cannot change the factory cannot write one down.
    $colleague = User::factory()->create();
    grant($factory->project, $colleague, 'member');
    $this->actingAs($colleague)->post("/factories/{$factory->uuid}/preferences", ['text' => 'x'])->assertForbidden();
});

test('the settings bundle lists the newest runs as jobs', function () {
    FactoryAgent::fake(['Done.']);
    [$owner, $factory] = workspaceFactory();
    $job = $factory->cronJobs()->create(['name' => 'Nightly', 'schedule' => '0 3 * * *', 'prompt' => 'Check.']);
    app(CronRunner::class)->fire($job, now()->format('Y-m-d H:i'));

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertOk()
        ->assertJsonCount(1, 'jobs')->assertJsonPath('jobs.0.title', 'Scheduled: Nightly')->assertJsonPath('jobs.0.status', 'completed')
        ->assertJsonPath('jobs.0.scheduled', true)->assertJsonPath('jobs.0.agent', 'Lead');
});

test('today\'s cost is free for a local model, priced for a hosted one, and never guessed', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);
    config(['ai.providers.ollama.driver' => 'ollama', 'factory.prices' => ['anthropic/big' => [3.0, 15.0]]]);

    $reply = function ($agent, string $provider, string $model, int $in, int $out, $at = null) use ($factory, $owner) {
        $c = $factory->conversations()->create(['agent_id' => $agent->id, 'started_by_user_id' => $owner->id, 'title' => 'c']);
        DB::table('agent_conversation_messages')->insert(['id' => (string) Str::uuid7(), 'conversation_id' => $c->id, 'agent' => 'x', 'role' => 'assistant', 'content' => 'ok', 'attachments' => '[]', 'steps' => '[]',
            'usage' => json_encode(['input_tokens' => $in, 'output_tokens' => $out]), 'meta' => json_encode(['provider' => $provider, 'model' => $model]), 'status' => 'completed', 'created_at' => $at ?? now(), 'updated_at' => $at ?? now()]);
    };
    $reply($lead, 'ollama', 'local', 5000, 5000);
    $reply($member, 'anthropic', 'big', 1_000_000, 100_000);
    $reply($member, 'anthropic', 'unlisted', 2000, 1000);
    $reply($member, 'anthropic', 'big', 1_000_000, 1_000_000, now()->subDays(2));

    $cost = Cost::today($factory);
    expect($cost['total'])->toBe(4.5)->and($cost['tokens'])->toBe(1_113_000)->and($cost['unpriced_tokens'])->toBe(3000)
        ->and($cost['agents'][$lead->id])->toBe(['cost' => 0.0, 'tokens' => 10000, 'unpriced_tokens' => 0])
        ->and($cost['agents'][$member->id]['cost'])->toBe(4.5);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('cost.total', 4.5)->where('cost.unpriced_tokens', 3000)->where('team.0.cost_today', 0)->where('team.1.cost_today', 4.5)->where('team.1.unpriced_tokens_today', 3000));
});

test('a lead on a CLI is told who is on the team and how each runs, and that it cannot hand work over there', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();
    $lead->update(['runtime' => 'claude-cli', 'model' => 'haiku']);
    config(['factory.default_provider' => 'ollama', 'factory.default_model' => 'small']);
    FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);

    $facts = $lead->fresh()->teamFacts();
    expect($facts)->toContain('Your team right now')->toContain('- lead (Lead), the lead: runs on claude-cli, model haiku')
        ->toContain('- docs (Docs), a member: runs on the factory agent, model ollama small. Lane: Writes the docs.')
        ->toContain('none of the team tools are switched on');

    // It goes with every message, because a resumed CLI session keeps the instructions it started with.
    $withTeam = new ReflectionMethod(CliRuntime::class, 'withTeam');
    $sent = $withTeam->invoke(app(ClaudeCliRuntime::class), $lead->fresh(), 'Who is on the team?');
    expect($sent)->toContain('runs on claude-cli, model haiku')->toEndWith("\n\nWho is on the team?")->toContain('give work to members with team_send')->toContain('You have factory tools in this turn');

    // Without its team tools the lead is told it cannot act.
    DB::table('factory_agent_tool')->where('agent_id', $lead->id)->update(['enabled' => false]);
    expect($withTeam->invoke(app(ClaudeCliRuntime::class), $lead->fresh(), 'Hi'))->toContain('none of the team tools are switched on')->not->toContain('You have factory tools');

    // An agent with no tools and no team gets its message as written.
    [, $alone] = workspaceFactory();
    DB::table('factory_agent_tool')->where('agent_id', $alone->lead()->id)->update(['enabled' => false]);
    expect($withTeam->invoke(app(ClaudeCliRuntime::class), $alone->lead(), 'Hello'))->toBe('Hello');
});

test('a person switches an agent to another runtime and model in one step, and back', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['runtime' => 'claude-cli', 'model' => 'haiku'])->assertSessionHasNoErrors();
    expect([$lead->fresh()->runtime, $lead->fresh()->model])->toBe(['claude-cli', 'haiku']);

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['runtime' => 'claude-cli', 'model' => null])->assertSessionHasNoErrors();
    expect($lead->fresh()->model)->toBeNull();

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['runtime' => 'laravel-ai', 'provider' => 'ollama', 'model' => 'small'])->assertSessionHasNoErrors();
    expect([$lead->fresh()->runtime, $lead->fresh()->provider, $lead->fresh()->model])->toBe(['laravel-ai', 'ollama', 'small']);
});

test('deciding an approval tells the conversation that asked, so the agent makes the call again by itself', function () {
    [$owner, $factory] = workspaceFactory();
    $lead = $factory->lead();
    $ops = FactoryOperations::for($factory);
    $conversation = $ops->conversationStart(Actor::human($owner));
    $folder = $ops->pageCreate(Actor::human($owner), ['title' => 'Old', 'kind' => 'folder']);
    $ops->pageCreate(Actor::human($owner), ['title' => 'Inside', 'html' => 'x', 'parent_id' => $folder->id]);
    $context = new ToolContext($factory, $lead, $conversation, $owner);

    $asked = app(ToolExecutor::class)->execute(ToolRegistry::find('delete_page'), $context, ['id' => $folder->id]);
    expect($asked['approval_required'])->toBeTrue();

    // The agent's next turn is the automatic message, and in it the agent makes the same call, which now goes through.
    FactoryAgent::fake(function ($prompt) use ($context, $folder) {
        $done = app(ToolExecutor::class)->execute(ToolRegistry::find('delete_page'), $context, ['id' => $folder->id]);

        return 'Deleted '.($done['deleted'] ?? 0).' items.';
    });
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/approvals/{$asked['approval_id']}/decide", ['decision' => 'approve'])->assertSessionHasNoErrors();

    $messages = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('id')->pluck('content', 'role');
    expect($messages['user'])->toContain("I approved request {$asked['approval_id']}")->toContain('delete_page with the same arguments')
        ->and($messages['assistant'])->toBe('Deleted 2 items.')->and($factory->pages()->count())->toBe(0);
    // The chat shows the decision as a card read from the request, not as the raw automatic message.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn ($page) => $page
        ->where('conversation.messages.0.reply.kind', 'approved')->where('conversation.messages.0.reply.title', "Approved request {$asked['approval_id']}"));

    // A denial is told too, and nothing is done.
    $second = $ops->pageCreate(Actor::human($owner), ['title' => 'Keep', 'kind' => 'folder']);
    $ops->pageCreate(Actor::human($owner), ['title' => 'Inside', 'html' => 'x', 'parent_id' => $second->id]);
    $again = app(ToolExecutor::class)->execute(ToolRegistry::find('delete_page'), $context, ['id' => $second->id]);
    FactoryAgent::fake(['Understood. I will leave it.']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/approvals/{$again['approval_id']}/decide", ['decision' => 'deny'])->assertSessionHasNoErrors();
    expect(ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', 'user')->orderByDesc('id')->value('content'))->toContain("I denied request {$again['approval_id']}")
        ->and($factory->pages()->count())->toBe(2);
});

test('an approval decided while the agent is still answering is told to it once that answer has ended', function () {
    [$owner, $factory] = workspaceFactory();
    $ops = FactoryOperations::for($factory);
    $conversation = $ops->conversationStart(Actor::human($owner));
    $folder = $ops->pageCreate(Actor::human($owner), ['title' => 'Old', 'kind' => 'folder']);
    $ops->pageCreate(Actor::human($owner), ['title' => 'Inside', 'html' => 'x', 'parent_id' => $folder->id]);
    $asked = app(ToolExecutor::class)->execute(ToolRegistry::find('delete_page'), new ToolContext($factory, $factory->lead(), $conversation, $owner), ['id' => $folder->id]);

    // The agent asked and is still finishing that same answer when the person approves.
    $conversation->update(['turn_status' => 'thinking']);
    Queue::fake([TellApprovalAsker::class]);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/approvals/{$asked['approval_id']}/decide", ['decision' => 'approve'])->assertSessionHasNoErrors();

    expect(ConversationMessage::query()->where('conversation_id', $conversation->id)->count())->toBe(0);
    Queue::assertPushed(TellApprovalAsker::class, fn (TellApprovalAsker $job) => $job->approvalId === $asked['approval_id'] && $job->approved);

    // Still answering: the job waits. Once the answer has ended, the agent is told.
    $job = new TellApprovalAsker($asked['approval_id'], $owner->id, true);
    expect($job->tell())->toBeFalse();
    $conversation->update(['turn_status' => 'idle']);
    FactoryAgent::fake(['Done.']);
    expect($job->tell())->toBeTrue()
        ->and(ConversationMessage::query()->where('conversation_id', $conversation->id)->where('role', 'user')->value('content'))->toContain("I approved request {$asked['approval_id']}");
});
