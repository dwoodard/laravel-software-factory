<?php

use App\Jobs\ExecuteWorkflowRun;
use App\Jobs\ReplyToConversation;
use Tests\TestCase;

uses(TestCase::class);

test('the run, worker, queue and stale timeouts are ordered so a long run is neither killed early nor started twice', function () {
    $run = config('factory.run_timeout_seconds');
    $worker = config('horizon.defaults.supervisor-1.timeout');
    $retryAfter = config('queue.connections.redis.retry_after');

    expect((new ExecuteWorkflowRun(1))->timeout)->toBe($run)
        ->and($run)->toBe(1800)
        ->and($worker)->toBeGreaterThan($run)
        ->and($worker)->toBeGreaterThan((new ReflectionClass(ReplyToConversation::class))->getProperty('timeout')->getDefaultValue())
        ->and($retryAfter)->toBeGreaterThan($worker)
        ->and(config('factory.stale_after_seconds'))->toBeGreaterThanOrEqual($run + 300);
});
