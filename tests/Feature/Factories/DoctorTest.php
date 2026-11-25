<?php

use App\Models\User;
use App\Services\Doctor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('the scheduler check fails until factory:cron has run in the last two minutes', function () {
    $doctor = app(Doctor::class);
    expect($doctor->scheduler()['status'])->toBe('fail');

    $this->artisan('factory:cron')->assertSuccessful();
    expect($doctor->scheduler()['status'])->toBe('ok');

    $this->travel(3)->minutes();
    expect($doctor->scheduler())->status->toBe('fail')->detail->toContain('180s ago');

    // Redis returns the stored number as a string.
    Cache::forever(Doctor::HEARTBEAT_KEY, (string) now()->getTimestamp());
    expect($doctor->scheduler()['status'])->toBe('ok');
});

test('a runtime an agent uses that cannot answer fails the check', function () {
    teamFactory(User::factory()->create())->lead()->update(['runtime' => 'pi-durable']);

    $checks = collect(app(Doctor::class)->agentRuntimes())->keyBy('check');

    expect($checks['Runtime pi-durable']['status'])->toBe('fail');
});

test('a hosted model with no price is a warning, and a local one needs none', function () {
    $lead = teamFactory(User::factory()->create())->lead();
    $lead->update(['runtime' => 'claude-cli', 'provider' => null, 'model' => 'sonnet']);
    config(['factory.prices' => []]);

    expect(app(Doctor::class)->prices()[0])->status->toBe('warn')->detail->toContain('claude-cli/sonnet');

    config(['factory.prices' => ['claude-cli/sonnet' => [3.0, 15.0]]]);
    expect(app(Doctor::class)->prices()[0]['status'])->toBe('ok');
});

test('the command exits non-zero when a check fails', function () {
    $this->artisan('factory:doctor')->expectsOutputToContain('Scheduler')->assertFailed();
});
