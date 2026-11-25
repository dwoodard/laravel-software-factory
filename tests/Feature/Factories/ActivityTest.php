<?php

use App\Models\User;
use App\Services\Activity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('a summary longer than its column is cut to fit, so MySQL never fails the action', function () {
    $factory = teamFactory(User::factory()->create());

    $event = Activity::record($factory, 'file.written', 'Wrote '.str_repeat('deep/', 80).'file.php');

    expect(mb_strlen($event->fresh()->summary))->toBe(255)->and($event->summary)->toEndWith('…');
});
