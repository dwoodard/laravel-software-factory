<?php

use App\Enums\RunStatus;
use App\Enums\StepType;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use App\Services\AgentRuntimes\PiDurableRuntime;

test('factory step types are declared', function () {
    expect(StepType::cases())->toHaveCount(6)
        ->and(RunStatus::Waiting->value)->toBe('waiting');
});

test('runtime adapters clearly report unavailable until implemented', function () {
    expect((new LaravelAiRuntime())->available())->toBeFalse()
        ->and((new PiDurableRuntime())->available())->toBeFalse();
});
