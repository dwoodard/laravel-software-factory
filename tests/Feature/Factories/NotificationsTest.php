<?php

use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\User;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Services\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const TOPIC = 'factory-test-topic-a1b2c3d4e5';

/** @return array{0: User, 1: FactoryInstance} an owner with ntfy set up, quiet hours that never apply, and their factory */
function notifiedOwner(array $settings = []): array
{
    $owner = User::factory()->create(['notification_settings' => $settings + ['channel' => 'ntfy', 'ntfy_topic' => TOPIC, 'quiet_start' => '00:00', 'quiet_end' => '00:00', 'timezone' => 'UTC']]);
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $owner), 'project')->create();
    $factory->createDefaultAgent();

    return [$owner, $factory];
}

function askAQuestion(FactoryInstance $factory, string $question = 'Which branch?'): void
{
    FactoryOperations::for($factory)->decisionAsk(Actor::agent($factory->lead()), $question, []);
}

test('what waits for the owner is queued for them, and a member or someone without a channel gets nothing', function () {
    [$owner, $factory] = notifiedOwner();
    $member = User::factory()->create(['notification_settings' => ['channel' => 'ntfy', 'ntfy_topic' => TOPIC]]);
    grant($factory->project, $member, 'member');
    $plain = User::factory()->create();
    grant($factory->project, $plain, 'owner');

    askAQuestion($factory);
    $item = FactoryOperations::for($factory)->workItemCreate(Actor::human($owner), ['title' => 'Greet']);
    FactoryOperations::for($factory)->specDraft(Actor::agent($factory->lead()), $item, ['goal' => 'Greets.', 'criteria' => [['text' => 'Reads well', 'kind' => 'review']]]);
    FactoryOperations::for($factory)->specDraft(Actor::human($owner), $item, ['goal' => 'Greets.', 'criteria' => [['text' => 'Reads well', 'kind' => 'review']]]);

    expect(DB::table('factory_notifications')->pluck('user_id')->unique()->all())->toBe([$owner->id])
        ->and(DB::table('factory_notifications')->pluck('kind')->all())->toBe(['decision', 'spec']);
});

test('one push carries the first thing waiting with a count of the rest, and its link signs in and opens the item', function () {
    Http::fake(['ntfy.sh/*' => Http::response('ok')]);
    [$owner, $factory] = notifiedOwner();
    $item = FactoryOperations::for($factory)->workItemCreate(Actor::human($owner), ['title' => 'Greet']);
    FactoryOperations::for($factory)->specDraft(Actor::agent($factory->lead()), $item, ['goal' => 'Greets.', 'criteria' => [['text' => 'Reads well', 'kind' => 'review']]]);
    askAQuestion($factory);

    expect(app(Notifier::class)->flush())->toBe(1);

    $sent = null;
    Http::assertSent(function (Request $request) use (&$sent) {
        $sent = $request;

        return $request->url() === 'https://ntfy.sh/'.TOPIC;
    });
    expect($sent->body())->toContain('A spec waits for your approval: Greet')->toContain('And 1 more')
        ->and(DB::table('factory_notifications')->whereNull('sent_at')->count())->toBe(0);

    $this->get(parse_url($sent->header('Click')[0], PHP_URL_PATH))->assertRedirect("/factories/{$factory->uuid}?item={$item->id}");
    $this->assertAuthenticatedAs($owner);
    // The link works once.
    auth()->logout();
    $this->get(parse_url($sent->header('Click')[0], PHP_URL_PATH))->assertNotFound();
});

test('a person hears at most once every 15 minutes, never in quiet hours, and a channel that is down is tried again', function () {
    Http::fake(['ntfy.sh/*' => Http::sequence()->push('down', 500)->push('ok')->push('ok')]);
    [$owner, $factory] = notifiedOwner();

    askAQuestion($factory, 'First?');
    expect(app(Notifier::class)->flush())->toBe(0)->and(DB::table('factory_notifications')->whereNull('sent_at')->count())->toBe(1);
    expect(app(Notifier::class)->flush())->toBe(1);

    askAQuestion($factory, 'Second?');
    expect(app(Notifier::class)->flush())->toBe(0);
    $this->travel(16)->minutes();
    expect(app(Notifier::class)->flush())->toBe(1);

    $owner->update(['notification_settings' => ['quiet_start' => '00:00', 'quiet_end' => '23:59'] + $owner->notification_settings]);
    $this->travel(16)->minutes();
    askAQuestion($factory, 'Third?');
    expect(app(Notifier::class)->flush())->toBe(0)->and(DB::table('factory_notifications')->whereNull('sent_at')->count())->toBe(1);
});

test('a person sets their channel on their profile, and a short ntfy topic is refused', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/notifications', ['channel' => 'ntfy', 'ntfy_topic' => 'short', 'quiet_start' => '22:00', 'quiet_end' => '07:00', 'timezone' => 'America/Denver'])->assertSessionHasErrors('ntfy_topic');
    $this->actingAs($user)->patch('/settings/notifications', ['channel' => 'ntfy', 'ntfy_topic' => TOPIC, 'quiet_start' => '22:00', 'quiet_end' => '07:00', 'timezone' => 'America/Denver'])->assertSessionHasNoErrors();

    expect($user->refresh()->notification_settings)->toMatchArray(['channel' => 'ntfy', 'ntfy_topic' => TOPIC, 'timezone' => 'America/Denver'])
        ->and(Notifier::channel($user))->not->toBeNull();
});
