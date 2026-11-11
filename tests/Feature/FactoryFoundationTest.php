<?php

use App\Enums\RunStatus;
use App\Enums\StepType;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use App\Services\AgentRuntimes\PiDurableRuntime;
use Tests\TestCase;

uses(TestCase::class);

test('factory step types are declared', function () {
    expect(StepType::cases())->toHaveCount(6)
        ->and(RunStatus::Waiting->value)->toBe('waiting');
});

test('laravel-ai availability follows the configured provider key and pi-durable stays unavailable', function () {
    config(['factory.default_provider' => 'gemini', 'ai.providers.gemini.key' => null]);
    expect(app(LaravelAiRuntime::class)->available())->toBeFalse();

    config(['ai.providers.gemini.key' => 'test-key']);
    expect(app(LaravelAiRuntime::class)->available())->toBeTrue()
        ->and((new PiDurableRuntime)->available())->toBeFalse();
});
