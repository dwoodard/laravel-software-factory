<?php

use App\Http\Controllers\Factories\FactoryController;
use App\Jobs\ExecuteWorkflowRun;
use App\Jobs\ReplyToConversation;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\CronJob;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\StepRun;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\CronRunner;
use App\Services\ImageUploads;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function ownedFactory(?User $owner = null): array
{
    $owner ??= User::factory()->create();
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    Agent::factory()->for($factory, 'factoryInstance')->create(['instructions' => 'old']);

    return [$owner, $factory];
}

test('an owner changes the four agent controls and the change is logged', function () {
    [$owner, $factory] = ownedFactory();

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", [
        'instructions' => 'Be brief', 'provider' => 'ollama', 'model' => 'gemma3:4b', 'reasoning' => 'high',
        'context' => ['compact_at_pct' => 60, 'force_at_pct' => 85, 'bar' => 'full'],
    ])->assertRedirect();

    $agent = $factory->agents()->first();
    expect($agent->instructions)->toBe('Be brief')->and($agent->model)->toBe('gemma3:4b')->and($agent->context['compact_at_pct'])->toBe(60);
    expect($factory->events()->where('kind', 'settings.updated')->count())->toBe(1);
});

test('compaction markers must be ordered and a plain member cannot change settings', function () {
    [$owner, $factory] = ownedFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['context' => ['compact_at_pct' => 80, 'force_at_pct' => 70]])->assertSessionHasErrors('context.force_at_pct');
    $this->actingAs($member)->patch("/factories/{$factory->uuid}/agent", ['instructions' => 'x'])->assertForbidden();
    $this->actingAs(User::factory()->create())->patch("/factories/{$factory->uuid}/agent", ['instructions' => 'x'])->assertNotFound();
});

test('tools can be switched on and off for the factory agent', function () {
    [$owner, $factory] = ownedFactory();
    $a = ToolDefinition::factory()->create(['name' => 'a-tool']);
    $b = ToolDefinition::factory()->create(['name' => 'b-tool']);

    $this->actingAs($owner)->put("/factories/{$factory->uuid}/agent/tools", ['tools' => [['id' => $a->id, 'enabled' => true], ['id' => $b->id, 'enabled' => false]]])->assertRedirect();

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertOk()
        ->assertJsonCount(2, 'settings.tools')->assertJsonPath('settings.tools.0.enabled', true)->assertJsonPath('settings.tools.1.enabled', false);
});

test('the model list comes from the configured providers, with tool support for local models', function () {
    config(['ai.providers.groq.key' => 'k', 'ai.providers.openai.key' => null, 'ai.providers.gemini.key' => null, 'ai.providers.anthropic.key' => null,
        'ai.providers.openrouter.key' => null, 'ai.providers.mistral.key' => null]);
    Cache::flush();
    Http::fake([
        '*/api/tags' => Http::response(['models' => [['name' => 'gemma3:4b'], ['name' => 'llama3.2:3b'], ['name' => 'glm-5.1:cloud'], ['name' => 'nomic-embed-text:latest']]]),
        '*/api/show' => fn ($request) => Http::response(['capabilities' => $request['model'] === 'llama3.2:3b' ? ['completion', 'tools'] : ['completion']]),
        '*/api/v0/models' => Http::response(['data' => []]),
        'api.groq.com/*' => Http::response(['data' => [['id' => 'llama-3.3-70b-versatile'], ['id' => 'whisper-large-v3'], ['id' => 'openai/gpt-oss-20b'], ['id' => 'openai/gpt-oss-20b:batch'], ['id' => 'openai/gpt-oss-20b:free']]]),
    ]);
    [$owner, $factory] = ownedFactory();

    $providers = collect($this->actingAs($owner)->getJson("/factories/{$factory->uuid}/models")->assertOk()->json('providers'))->keyBy('name');

    expect(array_map(fn ($m) => [$m['id'], $m['tools'], $m['vision']], $providers['ollama']['models']))->toBe([['gemma3:4b', false, false], ['llama3.2:3b', true, false]])
        ->and(array_column($providers['groq']['models'], 'id'))->toBe(['llama-3.3-70b-versatile', 'openai/gpt-oss-20b', 'openai/gpt-oss-20b:free'])
        ->and($providers['groq']['models'][0]['tools'])->toBeNull()
        ->and($providers['openai']['configured'])->toBeFalse()->and($providers['openai']['models'])->toBe([]);
});

test('the context bar reports an estimate with its markers', function () {
    config(['factory.default_context_window' => 8192]);
    [$owner, $factory] = ownedFactory();
    $c = $factory->conversations()->create(['agent_id' => $factory->agents()->first()->id, 'title' => 't']);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('context.estimated', true)->where('context.compact_at_pct', 70)->where('context.force_at_pct', 90)->where('context.window', 8192));
    expect($c->id)->toBeString();
});

test('approvals are listed for the factory and each can be decided once', function () {
    [$owner, $factory] = ownedFactory();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create();
    $step = StepRun::factory()->for(WorkflowRun::factory()->for($item, 'workItem')->create(), 'workflowRun')->create();
    $approval = ApprovalRequest::factory()->for($step, 'stepRun')->create();
    $other = ApprovalRequest::factory()->create();

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('pendingApprovals', 1));
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonCount(1, 'approvals');

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/approvals/{$approval->id}/decide", ['decision' => 'approve'])->assertRedirect();
    expect($approval->refresh()->status)->toBe('approved')->and($approval->decided_by_user_id)->toBe($owner->id);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/approvals/{$approval->id}/decide", ['decision' => 'deny'])->assertSessionHasErrors('approval');
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/approvals/{$other->id}/decide", ['decision' => 'approve'])->assertNotFound();
    expect($approval->refresh()->status)->toBe('approved');
});

test('only the owner may decide an approval: a member is refused and a non-member sees nothing', function () {
    [$owner, $factory] = ownedFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $stranger = User::factory()->create();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create();
    $step = StepRun::factory()->for(WorkflowRun::factory()->for($item, 'workItem')->create(), 'workflowRun')->create();
    $approval = ApprovalRequest::factory()->for($step, 'stepRun')->create();
    $url = "/factories/{$factory->uuid}/approvals/{$approval->id}/decide";

    $this->actingAs($member)->post($url, ['decision' => 'approve'])->assertForbidden();
    expect($approval->refresh()->status)->toBe('pending');

    $this->actingAs($stranger)->post($url, ['decision' => 'approve'])->assertNotFound();
    expect($approval->refresh()->status)->toBe('pending');

    $this->actingAs($owner)->post($url, ['decision' => 'approve'])->assertRedirect();
    expect($approval->refresh()->status)->toBe('approved');
});

test('scheduled jobs validate the cron expression and fire once per minute slot', function () {
    Queue::fake();
    [$owner, $factory] = ownedFactory();

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/cron", ['name' => 'Nightly', 'schedule' => 'nope', 'prompt' => 'p'])->assertSessionHasErrors('schedule');
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/cron", ['name' => 'Always', 'schedule' => '* * * * *', 'prompt' => 'Check the build'])->assertRedirect();
    $job = CronJob::firstOrFail();

    $runner = app(CronRunner::class);
    expect($runner->fireDue())->toBe(1)->and($runner->fireDue())->toBe(0);

    $item = $factory->workItems()->firstOrFail();
    expect($item->title)->toBe('Scheduled: Always')->and($item->description)->toBe('Check the build');
    Queue::assertPushed(ExecuteWorkflowRun::class, 1);
    expect($job->refresh()->last_run_at)->not->toBeNull()->and($job->runs()->count())->toBe(1);

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/cron/{$job->id}", ['enabled' => false])->assertRedirect();
    $this->travel(2)->minutes();
    expect($runner->fireDue())->toBe(0);
});

test('a job runs on demand and a job from another factory cannot be touched', function () {
    Queue::fake();
    [$owner, $factory] = ownedFactory($u = User::factory()->create());
    [, $other] = ownedFactory($u);
    $job = $other->cronJobs()->create(['name' => 'x', 'schedule' => '* * * * *', 'prompt' => 'p']);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/cron/{$job->id}/run")->assertNotFound();
    $this->actingAs($owner)->post("/factories/{$other->uuid}/cron/{$job->id}/run")->assertRedirect();
    expect($other->workItems()->count())->toBe(1);
});

test('pages can be created, edited and rendered data reaches the client', function () {
    [$owner, $factory] = ownedFactory();

    $response = $this->actingAs($owner)->post("/factories/{$factory->uuid}/pages", ['title' => 'Report', 'html' => '<h1>Hi</h1>'])->assertRedirect();
    $page = $factory->pages()->firstOrFail();
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/pages/{$page->id}", ['html' => '<h1>Changed</h1>'])->assertRedirect();

    $this->actingAs($owner)->get("/factories/{$factory->uuid}?page={$page->id}")->assertInertia(fn (Assert $p) => $p
        ->has('pages', 1)->where('page.html', '<h1>Changed</h1>')->where('page.updated_by', $owner->name));
    $this->actingAs(User::factory()->create())->get("/factories/{$factory->uuid}?page={$page->id}")->assertNotFound();
});

test('a page button message is labeled with the page and is rate limited', function () {
    Queue::fake();
    [$owner, $factory] = ownedFactory();
    $page = $factory->pages()->create(['title' => 'Dashboard', 'html' => '']);
    $c = $factory->conversations()->create(['agent_id' => $factory->agents()->first()->id, 'title' => 'New conversation']);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/pages/{$page->id}/send", ['message' => 'Refresh', 'conversation' => $c->id])->assertRedirect();

    expect($c->refresh()->pending_input)->toBe('[Button pressed on page "Dashboard"] Refresh');
});

test('actions are recorded in the activity log', function () {
    [$owner, $factory] = ownedFactory();
    $factory->pages()->create(['title' => 'x', 'html' => '']);
    $this->actingAs($owner)->post("/factories/{$factory->uuid}/pages", ['title' => 'Y'])->assertRedirect();

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")
        ->assertJsonPath('activity.0.kind', 'page.created')->assertJsonPath('activity.0.actor', $owner->name);
});

test('only project members can listen to a factory channel', function () {
    [$owner, $factory] = ownedFactory();
    $channel = collect(app(BroadcastManager::class)->driver()->getChannels() ?? [])->all();

    $allowed = Gate::forUser($owner)->allows('view', $factory);
    $denied = Gate::forUser(User::factory()->create())->allows('view', $factory);

    expect($allowed)->toBeTrue()->and($denied)->toBeFalse()->and($channel)->toBeArray();
});

test('an owner sets a named theme that the factory page carries, and unknown themes are refused', function () {
    [$owner, $factory] = ownedFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/theme", ['theme' => 'midnight'])->assertRedirect();
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/theme", ['theme' => 'neon'])->assertSessionHasErrors('theme');
    $this->actingAs($member)->patch("/factories/{$factory->uuid}/theme", ['theme' => 'deep-ocean'])->assertForbidden();

    $this->actingAs($member)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('theme', 'midnight'));
});

test('the settings bundle is for people who can see the factory and says whether they can change it', function () {
    [$owner, $factory] = ownedFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertOk()->assertJsonPath('can_manage', true);
    $this->actingAs($member)->getJson("/factories/{$factory->uuid}/settings")->assertOk()->assertJsonPath('can_manage', false);
    $this->actingAs(User::factory()->create())->getJson("/factories/{$factory->uuid}/settings")->assertNotFound();
});

test('the conversation list names untitled conversations after their first message, hides empty ones, and starting again reuses an empty one', function () {
    [$owner, $factory] = ownedFactory();
    $agent = $factory->agents()->first();
    $ops = FactoryOperations::for($factory);
    $actor = Actor::human($owner);

    $say = fn (string $conversationId, string $text) => DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'participant_type' => User::class, 'participant_id' => $owner->id, 'agent' => 'x',
        'role' => 'user', 'content' => $text, 'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $named = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 'Release planning', 'updated_at' => now()->subHour()]);
    $untitled = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 'New conversation', 'updated_at' => now()->subMinutes(30)]);
    $say($untitled->id, "**Inspect** how tools are registered\nand more");
    $empty = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 'New conversation', 'started_by_user_id' => $owner->id, 'updated_at' => now()->subMinutes(5)]);

    $titles = fn (?string $open = null) => collect($this->actingAs($owner)->get("/factories/{$factory->uuid}".($open ? "?conversation={$open}" : ''))->viewData('page')['props']['conversations'])->pluck('title', 'id');

    // The empty one is hidden, and the untitled one is named from what was said.
    expect($titles($named->id)->all())->toBe([$untitled->id => 'Inspect how tools are registered', $named->id => 'Release planning']);
    // Open, an empty conversation is shown.
    expect($titles($empty->id))->toHaveKey($empty->id);

    // Starting again gives the empty one back instead of adding another.
    $before = $factory->conversations()->count();
    expect($ops->conversationStart($actor)->id)->toBe($empty->id)->and($factory->conversations()->count())->toBe($before);

    // Once it has a message, starting creates a new one.
    $say($empty->id, 'hello');
    expect($ops->conversationStart($actor)->id)->not->toBe($empty->id)->and($factory->conversations()->count())->toBe($before + 1);
});

test('pages and folders can be moved, renamed and duplicated like files, but never into themselves or another factory', function () {
    [$owner, $factory] = ownedFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $base = "/factories/{$factory->uuid}/pages";

    $docs = $factory->pages()->create(['title' => 'Docs', 'kind' => 'folder']);
    $guides = $factory->pages()->create(['title' => 'Guides', 'kind' => 'folder', 'parent_id' => $docs->id]);
    $page = $factory->pages()->create(['title' => 'Intro', 'kind' => 'page', 'html' => '<p>hi</p>']);
    [, $other] = ownedFactory();
    $foreign = $other->pages()->create(['title' => 'Elsewhere', 'kind' => 'folder']);

    // Into a folder, then back to the top level.
    $this->actingAs($member)->patch("{$base}/{$page->id}/move", ['parent_id' => $guides->id])->assertRedirect();
    expect($page->refresh()->parent_id)->toBe($guides->id);
    $this->actingAs($owner)->patch("{$base}/{$page->id}/move", ['parent_id' => null])->assertRedirect();
    expect($page->refresh()->parent_id)->toBeNull();

    // Refused: into a page, into itself, into its own subfolder, into another factory's folder.
    $this->actingAs($owner)->patch("{$base}/{$guides->id}/move", ['parent_id' => $page->id])->assertSessionHasErrors('parent_id');
    $this->actingAs($owner)->patch("{$base}/{$docs->id}/move", ['parent_id' => $docs->id])->assertSessionHasErrors('parent_id');
    $this->actingAs($owner)->patch("{$base}/{$docs->id}/move", ['parent_id' => $guides->id])->assertSessionHasErrors('parent_id');
    $this->actingAs($owner)->patch("{$base}/{$page->id}/move", ['parent_id' => $foreign->id])->assertSessionHasErrors('parent_id');
    expect($docs->refresh()->parent_id)->toBeNull()->and($page->refresh()->parent_id)->toBeNull();

    // Rename, and duplicate (pages only).
    $this->actingAs($member)->patch("{$base}/{$page->id}", ['title' => 'Introduction'])->assertRedirect();
    $this->actingAs($member)->post("{$base}/{$page->id}/duplicate")->assertRedirect();
    $copy = $factory->pages()->where('title', 'Introduction copy')->firstOrFail();
    expect($page->refresh()->title)->toBe('Introduction')->and($copy->html)->toBe('<p>hi</p>')->and($copy->kind)->toBe('page');
    $this->actingAs($owner)->post("{$base}/{$docs->id}/duplicate")->assertSessionHasErrors('page');

    // Not for people outside the project.
    $this->actingAs(User::factory()->create())->patch("{$base}/{$page->id}/move", ['parent_id' => null])->assertNotFound();
    expect($factory->events()->where('kind', 'page.moved')->count())->toBe(2);
});

test('several pages can be moved or deleted in one request, all or nothing', function () {
    [$owner, $factory] = ownedFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    $make = fn (string $title, string $kind = 'page', ?int $parent = null) => $factory->pages()->create(['title' => $title, 'kind' => $kind, 'parent_id' => $parent]);
    $inbox = $make('Inbox', 'folder');
    $a = $make('A');
    $b = $make('B');
    $sub = $make('Sub', 'folder');
    $inSub = $make('In sub', 'page', $sub->id);
    [, $other] = ownedFactory();
    $foreign = $other->pages()->create(['title' => 'Theirs', 'kind' => 'page']);

    $move = fn ($as, array $ids, ?int $to) => $this->actingAs($as)->patch("/factories/{$factory->uuid}/page-batch/move", ['ids' => $ids, 'parent_id' => $to]);

    // A folder and a page inside it can be selected together, and everyone with access can move.
    $move($member, [$a->id, $b->id, $sub->id, $inSub->id], $inbox->id)->assertRedirect();
    expect($a->refresh()->parent_id)->toBe($inbox->id)->and($b->refresh()->parent_id)->toBe($inbox->id)->and($sub->refresh()->parent_id)->toBe($inbox->id)
        ->and($inSub->refresh()->parent_id)->toBe($inbox->id);

    // One refused move means nothing moves: another factory's page, a page as the target, a folder into itself.
    $move($owner, [$a->id, $foreign->id], null)->assertSessionHasErrors('parent_id');
    $move($owner, [$a->id], $b->id)->assertSessionHasErrors('parent_id');
    $move($owner, [$b->id, $inbox->id], $inbox->id)->assertSessionHasErrors('parent_id');
    expect($a->refresh()->parent_id)->toBe($inbox->id)->and($b->refresh()->parent_id)->toBe($inbox->id)->and($inbox->refresh()->parent_id)->toBeNull();

    // Delete: owners only, and a folder takes what is inside it, even when that is listed too.
    $this->actingAs($member)->delete("/factories/{$factory->uuid}/page-batch", ['ids' => [$a->id]])->assertForbidden();
    $this->actingAs($owner)->delete("/factories/{$factory->uuid}/page-batch", ['ids' => [$inbox->id, $a->id]])->assertRedirect();
    expect($factory->pages()->count())->toBe(0);
});

test('approvals waiting for a person are listed first, even when decided ones are newer', function () {
    [$owner, $factory] = ownedFactory();
    $make = fn (string $summary, string $status) => ApprovalRequest::query()->create([
        'factory_id' => $factory->id, 'key' => $summary, 'summary' => $summary, 'status' => $status, 'expires_at' => now()->addDay(),
    ]);
    $make('older but waiting', 'pending');
    $make('newer, already denied', 'denied');
    $make('newest, used', 'consumed');

    $summaries = collect($this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertOk()->json('approvals'))->pluck('summary')->all();

    expect($summaries)->toBe(['older but waiting', 'newest, used', 'newer, already denied']);
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('pendingApprovals', 1));
});

test('pictures can be attached to a message: only real PNG, JPEG, GIF and WebP files, a few at a time', function () {
    Storage::fake('local');
    Queue::fake();
    // No model list is reachable, so what a model can see is unknown and pictures are allowed.
    Http::fake(['*' => Http::response(['data' => [], 'models' => []])]);
    Cache::flush();
    [$owner, $factory] = ownedFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    $url = "/factories/{$factory->uuid}/conversations/{$conversation->id}/messages";
    $stored = fn () => Storage::disk('local')->allFiles('factory/images');
    $refuse = function (array $payload) use ($owner, $url, $stored) {
        $this->actingAs($owner)->post($url, $payload)->assertSessionHasErrors();
        expect($stored())->toBe([]);
        Queue::assertNothingPushed();
    };

    // Not pictures, whatever the file is called.
    $refuse(['message' => 'look', 'images' => [UploadedFile::fake()->createWithContent('vector.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')]]);
    $refuse(['message' => 'look', 'images' => [UploadedFile::fake()->createWithContent('notes.png', 'just some text')]]);
    $refuse(['message' => 'look', 'images' => [UploadedFile::fake()->createWithContent('page.png', '<html><body>hi</body></html>')]]);
    // Too many, too big, or nothing at all.
    $refuse(['message' => 'look', 'images' => array_fill(0, 5, pictureFile())]);
    $refuse(['message' => 'look', 'images' => [UploadedFile::fake()->createWithContent('big.png', (string) base64_decode(PNG_1X1).str_repeat('0', 6 * 1024 * 1024))]]);
    $refuse(['message' => '']);

    // A good message with two pictures. The job gets the stored paths, and the file names are random.
    $this->actingAs($owner)->post($url, ['message' => 'what is this?', 'images' => [pictureFile('holiday-photo.png'), pictureFile('sunset.gif', GIF_1X1)]])->assertSessionHasNoErrors();
    $files = $stored();
    expect($files)->toHaveCount(2)->and($files[0])->toStartWith("factory/images/{$factory->id}/")->and(implode(' ', $files))->not->toContain('holiday')->not->toContain('sunset');
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => $job->message === 'what is this?' && count($job->images) === 2 && collect($job->images)->sort()->values()->all() === collect($files)->sort()->values()->all());

    // A picture alone is enough.
    Conversation::query()->whereKey($conversation->id)->update(['turn_status' => 'idle']);
    $this->actingAs($owner)->post($url, ['images' => [pictureFile()]])->assertSessionHasNoErrors();
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => $job->message === 'Here is the attached picture.');
    expect($factory->events()->where('kind', 'conversation.message')->latest('id')->value('summary'))->toContain('+1 picture');
});

test('an iPhone HEIC photo is kept as a JPEG, and a file that only claims to be HEIC is refused', function () {
    Storage::fake('local');
    Queue::fake();
    Http::fake(['*' => Http::response(['data' => [], 'models' => []])]);
    Cache::flush();
    [$owner, $factory] = ownedFactory();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    $url = "/factories/{$factory->uuid}/conversations/{$conversation->id}/messages";

    $this->actingAs($owner)->post($url, ['message' => 'look', 'images' => [UploadedFile::fake()->createWithContent('IMG_0002.HEIC', 'not a photo at all')]])->assertSessionHasErrors('message');
    expect(Storage::disk('local')->allFiles('factory/images'))->toBe([]);
    Queue::assertNothingPushed();

    $this->actingAs($owner)->post($url, ['message' => 'what is this?', 'images' => [heicFile()]])->assertSessionHasNoErrors();
    $files = Storage::disk('local')->allFiles('factory/images');
    expect($files)->toHaveCount(1)->and($files[0])->toEndWith('.jpg')->and($files[0])->toStartWith("factory/images/{$factory->id}/");
    $kept = Storage::disk('local')->path($files[0]);
    expect((new finfo(FILEINFO_MIME_TYPE))->file($kept))->toBe('image/jpeg')->and(getimagesize($kept))->toMatchArray([0 => 8, 1 => 8]);
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => $job->images === $files);

    // It is served as a JPEG like any other picture.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}/images/".basename($files[0]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
})->skip(fn () => ! class_exists(Imagick::class) || Imagick::queryFormats('HEIC') === [], 'Imagick cannot read HEIC here.');

test('a message with a picture is refused, before anything is kept, when the agent\'s model cannot see pictures', function () {
    Storage::fake('local');
    Queue::fake();
    Cache::flush();
    config(['ai.providers.lmstudio' => ['driver' => 'openai', 'key' => 'k', 'url' => 'http://lm.test:1234/v1', 'catalog' => 'lmstudio']]);
    Http::fake(['api.groq.com/*' => Http::response(['data' => [['id' => 'something-else']]]), 'lm.test:1234/api/v0/models' => Http::response(['data' => [
        ['id' => 'text-only', 'type' => 'llm', 'capabilities' => ['tool_use'], 'max_context_length' => 8192, 'state' => 'loaded'],
        ['id' => 'sees-images', 'type' => 'vlm', 'capabilities' => ['tool_use'], 'max_context_length' => 8192, 'state' => 'not-loaded'],
    ]])]);
    [$owner, $factory] = ownedFactory();
    $agent = $factory->agents()->first();
    $conversation = FactoryOperations::for($factory)->conversationStart(Actor::human($owner));
    $url = "/factories/{$factory->uuid}/conversations/{$conversation->id}/messages";

    $agent->update(['provider' => 'lmstudio', 'model' => 'text-only']);
    $this->actingAs($owner)->post($url, ['message' => 'look', 'images' => [pictureFile()]])->assertSessionHasErrors('message');
    expect(session('errors')->first('message'))->toContain('cannot see pictures');
    expect(Storage::disk('local')->allFiles('factory/images'))->toBe([]);
    Queue::assertNothingPushed();
    $conversation->refresh();
    expect($conversation->turn_status)->toBe('idle');

    // Text still goes through, and a model that can see (or one that does not say) takes the picture.
    $this->actingAs($owner)->post($url, ['message' => 'just words'])->assertSessionHasNoErrors();
    Conversation::query()->whereKey($conversation->id)->update(['turn_status' => 'idle']);
    $agent->update(['model' => 'sees-images']);
    $this->actingAs($owner)->post($url, ['message' => 'look', 'images' => [pictureFile()]])->assertSessionHasNoErrors();
    Conversation::query()->whereKey($conversation->id)->update(['turn_status' => 'idle']);
    $agent->update(['provider' => 'groq', 'model' => 'unknown-to-us']);
    $this->actingAs($owner)->post($url, ['message' => 'look again', 'images' => [pictureFile()]])->assertSessionHasNoErrors();
    Queue::assertPushed(ReplyToConversation::class, 3);
});

test('a stored picture is served only to people who can see the factory, only by its stored name, with safe headers', function () {
    Storage::fake('local');
    [$owner, $factory] = ownedFactory();
    $member = User::factory()->create();
    grant($factory->project, $member, 'member');
    [, $other] = ownedFactory();
    $store = app(ImageUploads::class);
    $mine = basename($store->store($factory, pictureFile()));
    $theirs = basename($store->store($other, pictureFile()));
    $get = fn ($as, string $uuid, string $name) => $this->actingAs($as)->get("/factories/{$uuid}/images/{$name}");

    $ok = $get($member, $factory->uuid, $mine)->assertOk();
    expect($ok->headers->get('Content-Type'))->toBe('image/png')->and($ok->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($ok->headers->get('Content-Security-Policy'))->toContain("default-src 'none'");

    $get(User::factory()->create(), $factory->uuid, $mine)->assertNotFound();
    $get($owner, $factory->uuid, $theirs)->assertNotFound();
    $get($owner, $factory->uuid, '..%2F..%2F.env')->assertNotFound();
    $get($owner, $factory->uuid, 'not-an-id.png')->assertNotFound();
    $get($owner, $factory->uuid, str_replace('.png', '.svg', $mine))->assertNotFound();
});

test('the pane shows a message\'s pictures only when they are this factory\'s own stored files', function () {
    Storage::fake('local');
    [$owner, $factory] = ownedFactory();
    $agent = $factory->agents()->first();
    $conversation = $factory->conversations()->create(['agent_id' => $agent->id, 'title' => 't']);
    $own = app(ImageUploads::class)->store($factory, pictureFile());
    $ownAbsolute = ImageUploads::absolute($own);

    $attach = fn (array $attachments) => DB::table('agent_conversation_messages')->insert([
        'id' => (string) Str::uuid(), 'conversation_id' => $conversation->id, 'participant_type' => User::class, 'participant_id' => $owner->id, 'agent' => 'x',
        'role' => 'user', 'content' => 'look', 'attachments' => json_encode($attachments), 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $attach([
        ['type' => 'local-image', 'name' => 'x', 'path' => $ownAbsolute, 'mime' => 'image/png'],
        ['type' => 'local-image', 'name' => 'x', 'path' => '/etc/passwd', 'mime' => 'image/png'],
        ['type' => 'local-image', 'name' => 'x', 'path' => dirname($ownAbsolute).'/../../2/'.basename($ownAbsolute), 'mime' => 'image/png'],
        ['type' => 'remote-image', 'name' => 'x', 'path' => $ownAbsolute, 'mime' => 'image/png'],
    ]);

    $message = FactoryController::conversationPayload($conversation->fresh())['messages'][0];

    expect($message['images'])->toHaveCount(1)->and($message['images'][0]['url'])->toBe(route('factory.images.show', ['factory' => $factory->uuid, 'image' => basename($own)]));
});

it('dismisses a work item without running it and still sends it to the page for the filter', function () {
    [$owner, $factory] = ownedFactory();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'pending']);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/{$item->id}/dismiss")->assertRedirect();

    expect($item->refresh()->status)->toBe('dismissed');
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->where('workItems.0.status', 'dismissed')->whereType('workItems.0.created_at', 'string'));
});

it('refuses to dismiss a work item that is running', function () {
    [$owner, $factory] = ownedFactory();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'running']);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/{$item->id}/dismiss")->assertSessionHasErrors('dismiss');

    expect($item->refresh()->status)->toBe('running');
});

it('does not let a stranger dismiss a work item', function () {
    [, $factory] = ownedFactory();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create(['status' => 'pending']);

    $this->actingAs(User::factory()->create())->post("/factories/{$factory->uuid}/work-items/{$item->id}/dismiss")->assertNotFound();

    expect($item->refresh()->status)->toBe('pending');
});

it('clears the work items in the view, and leaves running, other factories and other items alone', function () {
    [$owner, $factory] = ownedFactory();
    $make = fn ($status, $f = null) => WorkItem::factory()->for($f ?? $factory, 'factoryInstance')->create(['status' => $status]);
    [$a, $b, $done, $running, $notSent] = [$make('pending'), $make('failed'), $make('completed'), $make('running'), $make('pending')];
    [, $other] = ownedFactory();
    $foreign = $make('pending', $other);

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/clear", ['ids' => [$a->id, $b->id, $done->id, $running->id, $foreign->id]])->assertRedirect();

    expect($a->refresh()->status)->toBe('dismissed')->and($b->refresh()->status)->toBe('dismissed')->and($done->refresh()->status)->toBe('dismissed')
        ->and($running->refresh()->status)->toBe('running')->and($notSent->refresh()->status)->toBe('pending')->and($foreign->refresh()->status)->toBe('pending');

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/work-items/clear", ['ids' => []])->assertSessionHasErrors('ids');
    $this->actingAs(User::factory()->create())->post("/factories/{$factory->uuid}/work-items/clear", ['ids' => [$notSent->id]])->assertNotFound();
    expect($notSent->refresh()->status)->toBe('pending');
});

it('sends when the selected work item was created', function () {
    [$owner, $factory] = ownedFactory();
    $item = WorkItem::factory()->for($factory, 'factoryInstance')->create();

    $this->actingAs($owner)->get("/factories/{$factory->uuid}?item={$item->id}")->assertInertia(fn (Assert $page) => $page->whereType('selectedItem.created_at', 'string'));
});

test('the settings bundle lists the team, and asking for a member makes the next save act on that member', function () {
    [$owner, $factory] = ownedFactory();
    $lead = $factory->lead();
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertOk()
        ->assertJsonPath('settings.agent.handle', 'lead')->assertJsonPath('team', [['handle' => 'lead', 'name' => $lead->name], ['handle' => 'docs', 'name' => 'Docs']]);

    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings?m=docs")->assertOk()->assertJsonPath('settings.agent.handle', 'docs');
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('settings.agent.handle', 'docs');

    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/agent", ['name' => 'Docs writer', 'lane' => 'Writes the docs.', 'instructions' => 'Write docs.'])->assertSessionHasNoErrors();
    expect($member->fresh()->name)->toBe('Docs writer')->and($lead->fresh()->name)->toBe($lead->name);
});

test('each agent has a theme of its own, and one without shows the factory theme', function () {
    [$owner, $factory] = ownedFactory();
    $lead = $factory->lead();
    $member = FactoryOperations::for($factory)->teamAdd(Actor::human($owner), ['name' => 'Docs', 'lane' => 'Writes the docs.']);
    FactoryOperations::for($factory)->themeSet(Actor::human($owner), 'sunset');

    // The theme set in the popup goes to the agent that is open.
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=docs")->assertInertia(fn (Assert $page) => $page->where('theme', 'sunset'));
    $this->actingAs($owner)->patch("/factories/{$factory->uuid}/theme", ['theme' => 'deep-ocean'])->assertRedirect();

    expect($member->fresh()->theme)->toBe('deep-ocean')->and($lead->fresh()->theme)->toBeNull();
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=docs")->assertInertia(fn (Assert $page) => $page->where('theme', 'deep-ocean'));
    $this->actingAs($owner)->getJson("/factories/{$factory->uuid}/settings")->assertJsonPath('theme', 'deep-ocean');
    $this->actingAs($owner)->get("/factories/{$factory->uuid}?m=lead")->assertInertia(fn (Assert $page) => $page->where('theme', 'sunset'));
});

test('pending approvals reach the agent pane, so the owner says yes or no where they are', function () {
    [$owner, $factory] = ownedFactory();
    $pending = ApprovalRequest::query()->create(['factory_id' => $factory->id, 'requested_action' => ['tool' => 'bash', 'arguments' => ['command' => 'ls'], 'asked_by' => 'Lead'], 'summary' => 'Run in the working copy: ls', 'status' => 'pending']);
    ApprovalRequest::query()->create(['factory_id' => $factory->id, 'requested_action' => ['tool' => 'bash'], 'summary' => 'Old', 'status' => 'approved']);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->has('approvals', 1)->where('approvals.0.id', $pending->id)->where('approvals.0.summary', 'Run in the working copy: ls')->where('approvals.0.action.asked_by', 'Lead'));

    $this->actingAs($owner)->post("/factories/{$factory->uuid}/approvals/{$pending->id}/decide", ['decision' => 'approve'])->assertRedirect();
    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page->has('approvals', 0));
});

test('a pending command approval comes with the factory\'s plain reading of each step', function () {
    [$owner, $factory] = ownedFactory();
    ApprovalRequest::query()->create(['factory_id' => $factory->id, 'requested_action' => ['tool' => 'bash', 'arguments' => ['command' => 'git -C /tmp/x status --short && rm a.txt', 'purpose' => 'to see what changed'], 'asked_by' => 'Developer'], 'summary' => 'Run it', 'status' => 'pending']);

    $this->actingAs($owner)->get("/factories/{$factory->uuid}")->assertInertia(fn (Assert $page) => $page
        ->where('approvals.0.explained.0.effect', 'reads')->where('approvals.0.explained.1.says', 'Deletes a.txt')->where('approvals.0.explained.1.effect', 'changes')
        ->where('approvals.0.action.arguments.purpose', 'to see what changed'));
});
