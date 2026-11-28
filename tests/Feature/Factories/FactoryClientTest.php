<?php

use App\Agents\FactoryAgent;
use App\Jobs\ExecuteWorkflowRun;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Activity;
use App\Services\LoginLinks;
use App\Support\Blueprints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function factoryFor(User $user, string $name = 'Billing'): FactoryInstance
{
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $user), 'project')->create(['name' => $name, 'slug' => strtolower($name)]);
    Agent::factory()->for($factory, 'factoryInstance')->create(['provider' => 'ollama', 'model' => 'test']);

    return $factory;
}

test('the factory list shows only factories the user can access', function () {
    $me = User::factory()->create();
    factoryFor($me, 'Mine');
    factoryFor(User::factory()->create(), 'Theirs');

    $this->actingAs($me)->get('/factories')->assertInertia(fn (Assert $page) => $page
        ->component('factories/Index')->has('projects', 1)->where('projects.0.factories.0.name', 'Mine'));
});

test('the factory list says for each factory whether it is live, who is on it, where it came from and what waits on you', function () {
    $me = User::factory()->create();
    $factory = factoryFor($me, 'Billing');
    $asker = $factory->agents()->first();
    $asked = $factory->conversations()->create(['agent_id' => $asker->id, 'title' => 'Billing plan']);
    $factory->decisions()->create(['agent_id' => $asker->id, 'question' => 'Which?', 'conversation_id' => $asked->id]);
    $factory->decisions()->create(['agent_id' => $factory->agents()->value('id'), 'question' => 'Done?', 'status' => 'answered']);
    ApprovalRequest::query()->create(['factory_id' => $factory->id, 'key' => 'k', 'summary' => 's', 'status' => 'pending', 'expires_at' => now()->addHour()]);
    ApprovalRequest::query()->create(['factory_id' => $factory->id, 'key' => 'k2', 'summary' => 's', 'status' => 'pending', 'expires_at' => now()->subHour()]);
    $factory->update(['settings' => ['stage' => 'empty', 'blueprint' => ['key' => 'dev-team', 'version' => 1]]]);
    Blueprints::seed();
    Activity::record($factory, 'x', 'Something happened');

    $this->actingAs($me)->get('/factories')->assertInertia(fn (Assert $page) => $page
        ->where('projects.0.factories.0.state', 'not-live')->where('projects.0.factories.0.meta', false)
        ->where('projects.0.factories.0.team', [$factory->agents()->value('name')])
        ->where('projects.0.factories.0.from', 'Dev team')
        // One open question and one approval that has not expired; the answered one and the expired one do not count.
        ->where('projects.0.factories.0.waiting', 2)
        // It goes to the agent that asked first, in the conversation it asked from.
        ->where('projects.0.factories.0.waiting_href', "/factories/{$factory->uuid}?m={$asker->handle}&conversation={$asked->id}")
        ->whereNot('projects.0.factories.0.active_at', null));

    $this->actingAs($me)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('waitingAt', "/factories/{$factory->uuid}?m={$asker->handle}&conversation={$asked->id}"));

    $factory->update(['status' => 'archived']);
    $this->actingAs($me)->get('/factories')->assertInertia(fn (Assert $page) => $page->where('projects.0.factories.0.state', 'retired'));
});

test('a project owner removes a project with its factories, and nobody else can, nor the meta-factory\'s project', function () {
    $me = User::factory()->create();
    $factory = factoryFor($me, 'Old');
    $project = $factory->project;
    $member = User::factory()->create();
    grant($project, $member, 'member');

    $this->actingAs($member)->delete("/projects/{$project->id}")->assertForbidden();
    $this->actingAs(User::factory()->create())->delete("/projects/{$project->id}")->assertNotFound();
    expect(Project::query()->whereKey($project->id)->exists())->toBeTrue();

    $this->actingAs($me)->delete("/projects/{$project->id}")->assertRedirect('/factories');
    expect(Project::query()->whereKey($project->id)->exists())->toBeFalse()
        ->and(FactoryInstance::query()->whereKey($factory->id)->exists())->toBeFalse();

    // A server admin may remove a project nobody owns, such as one left from a test, and the page offers it to them.
    $admin = User::factory()->create(['email' => 'admin@example.com']);
    config(['factory.admin_emails' => ['admin@example.com']]);
    $orphan = Project::factory()->create(['name' => 'Leftover']);
    $this->actingAs($admin)->get('/factories')->assertInertia(fn (Assert $page) => $page
        ->where('projects', fn ($projects) => collect($projects)->firstWhere('name', 'Leftover')['owner'] === true));
    $this->actingAs($me)->get('/factories')->assertInertia(fn (Assert $page) => $page
        ->where('projects', fn ($projects) => collect($projects)->firstWhere('name', 'Leftover') === null));
    $this->actingAs($admin)->delete("/projects/{$orphan->id}")->assertRedirect('/factories');
    expect(Project::query()->whereKey($orphan->id)->exists())->toBeFalse();

    // The project that holds the meta-factory stays, with a reason.
    $meta = factoryFor($me, 'Meta');
    $meta->update(['settings' => ['kind' => 'meta']]);
    $this->actingAs($me)->delete("/projects/{$meta->project_id}")->assertSessionHasErrors('project');
    expect(Project::query()->whereKey($meta->project_id)->exists())->toBeTrue();
});

test('a factory page loads its own data and is hidden from non-members', function () {
    $me = User::factory()->create();
    $a = factoryFor($me, 'A');
    $b = factoryFor($me, 'B');
    $a->workItems()->create(['title' => 'Only in A']);

    $this->actingAs($me)->get("/factories/{$a->uuid}")->assertInertia(fn (Assert $page) => $page
        ->component('factories/Show')->where('factory.name', 'A')->has('workItems', 1)->where('agent.provider', 'ollama'));
    $this->actingAs($me)->get("/factories/{$b->uuid}")->assertInertia(fn (Assert $page) => $page->has('workItems', 0));

    $this->actingAs(User::factory()->create())->get("/factories/{$a->uuid}")->assertNotFound();
});

test('opening a factory page creates nothing', function () {
    $me = User::factory()->create();
    $factory = factoryFor($me);

    $this->actingAs($me)->get("/factories/{$factory->uuid}")->assertOk();
    $this->actingAs($me)->get("/factories/{$factory->uuid}")->assertOk();

    expect(Conversation::count())->toBe(0)->and(FactoryInstance::count())->toBe(1);
});

test('a multi-turn conversation is stored and shared between members', function () {
    FactoryAgent::fake(['First answer', 'Second answer']);
    $me = User::factory()->create(['name' => 'Ada']);
    $factory = factoryFor($me);
    $colleague = User::factory()->create(['name' => 'Grace']);
    grant($factory->project, $colleague, 'member');

    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations")->assertRedirect();
    $conversation = Conversation::firstOrFail();

    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'Review billing'])->assertRedirect();
    $this->actingAs($colleague)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'Explain more'])->assertRedirect();

    expect($conversation->refresh()->turn_status)->toBe('idle')->and($conversation->title)->toBe('Review billing')
        ->and(ConversationMessage::where('conversation_id', $conversation->id)->count())->toBe(4);

    $this->actingAs($colleague)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.messages.0.author', 'Ada')->where('conversation.messages.1.content', 'First answer')
        ->where('conversation.messages.2.author', 'Grace')->has('conversation.messages', 4));
    expect(WorkItemCount())->toBe(0);
});

test('each message in a conversation carries the time it was sent, and the message still being answered has none', function () {
    FactoryAgent::fake(['First answer']);
    $me = User::factory()->create();
    $factory = factoryFor($me);
    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations")->assertRedirect();
    $conversation = Conversation::firstOrFail();

    $this->travelTo(now()->setDate(2026, 3, 4)->setTime(15, 42));
    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'Review billing'])->assertRedirect();
    $sent = now()->toIso8601String();

    $conversation->forceFill(['turn_status' => 'thinking', 'pending_input' => 'And the invoices'])->save();

    $this->actingAs($me)->get("/factories/{$factory->uuid}?conversation={$conversation->id}")->assertInertia(fn (Assert $page) => $page
        ->where('conversation.messages.0.at', $sent)->where('conversation.messages.1.at', $sent)
        ->where('conversation.pending.content', 'And the invoices')->where('conversation.pending.at', null));
});

function WorkItemCount(): int
{
    return WorkItem::count();
}

test('a conversation from another factory cannot be reached through this one', function () {
    $me = User::factory()->create();
    $a = factoryFor($me, 'A');
    $b = factoryFor($me, 'B');
    $conversation = $b->conversations()->create(['agent_id' => $b->agents()->first()->id, 'title' => 'x']);

    $this->actingAs($me)->post("/factories/{$a->uuid}/conversations/{$conversation->id}/messages", ['message' => 'hi'])->assertNotFound();
});

test('a failed turn is recorded on the conversation and a new message is allowed', function () {
    FactoryAgent::fake(fn () => throw new RuntimeException('model down'));
    $me = User::factory()->create();
    $factory = factoryFor($me);
    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations");
    $conversation = Conversation::firstOrFail();

    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'hello']);

    expect($conversation->refresh()->turn_status)->toBe('failed')->and($conversation->turn_error)->toBe('model down');
    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'again'])->assertRedirect();
});

test('a second message is rejected while the agent is still answering', function () {
    Queue::fake();
    $me = User::factory()->create();
    $factory = factoryFor($me);
    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations");
    $conversation = Conversation::firstOrFail();

    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'one']);
    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/messages", ['message' => 'two'])->assertSessionHasErrors('message');
});

test('a human creates a work item from a conversation and runs it', function () {
    Queue::fake();
    $me = User::factory()->create();
    $factory = factoryFor($me);
    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations");
    $conversation = Conversation::firstOrFail();

    $this->actingAs($me)->post("/factories/{$factory->uuid}/conversations/{$conversation->id}/work-items", ['title' => 'Fix the second issue'])->assertRedirect();
    $item = $factory->workItems()->firstOrFail();
    expect($item->conversation_id)->toBe($conversation->id);

    $this->actingAs($me)->post("/factories/{$factory->uuid}/work-items/{$item->id}/run")->assertRedirect();
    Queue::assertPushed(ExecuteWorkflowRun::class);
    expect($item->runs()->first()->requested_by_user_id)->toBe($me->id);

    $this->actingAs($me)->get("/factories/{$factory->uuid}?item={$item->id}")->assertInertia(fn (Assert $page) => $page
        ->where('selectedItem.title', 'Fix the second issue')->has('selectedItem.runs', 1)->where('active', true));
});

test('the sign-in link works once, for one factory, and expires', function () {
    $me = User::factory()->create();
    $factory = factoryFor($me);
    $link = app(LoginLinks::class)->create($me, $factory);

    $this->get($link)->assertRedirect("/factories/{$factory->uuid}");
    $this->assertAuthenticatedAs($me);

    auth()->logout();
    $this->get($link)->assertNotFound();

    $expired = app(LoginLinks::class)->create($me, $factory);
    $this->travel(61)->seconds();
    $this->get($expired)->assertNotFound();
});

test('the sign-in link is refused when membership has gone', function () {
    $me = User::factory()->create();
    $factory = factoryFor($me);
    $link = app(LoginLinks::class)->create($me, $factory);
    $factory->project->members()->detach($me->id);

    $this->get($link)->assertNotFound();
    $this->assertGuest();
});

test('the open-link API is for members only', function () {
    $me = User::factory()->create();
    $factory = factoryFor($me);

    Sanctum::actingAs(User::factory()->create(), ['*']);
    $this->postJson("/api/v1/factories/{$factory->id}/open-link")->assertNotFound();

    Sanctum::actingAs($me, ['*']);
    $this->postJson("/api/v1/factories/{$factory->id}/open-link")->assertOk()->assertJsonStructure(['url', 'expires_in']);
});

test('creating a factory through the API gives it a default agent and a uuid', function () {
    $me = User::factory()->create();
    $project = grant(Project::factory()->create(), $me);
    Sanctum::actingAs($me, ['*']);

    $data = $this->postJson("/api/v1/projects/{$project->id}/factories", ['name' => 'Fresh', 'slug' => 'fresh'])->assertCreated()->json('data');

    expect($data['uuid'])->toBeString()->and(FactoryInstance::find($data['id'])->agents()->count())->toBe(1);
});

test('every page shares only the factories the user can reach for the command palette', function () {
    $me = User::factory()->create();
    factoryFor($me, 'Mine');
    factoryFor(User::factory()->create(), 'Theirs');

    $this->actingAs($me)->get('/factories')->assertInertia(fn (Assert $page) => $page
        ->has('factoryLinks', 1)->where('factoryLinks.0.name', 'Mine'));
    $this->actingAs($me)->get('/settings/profile')->assertInertia(fn (Assert $page) => $page->has('factoryLinks', 1));
});
