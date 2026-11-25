<?php

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\StepRun;
use App\Models\ToolCall;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use App\Services\CronRunner;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** A runtime that, inside a cron-started run, calls tools the way the real runtime would: with the step and no person. */
function toolCallingRuntime(array $calls): void
{
    app()->instance(LaravelAiRuntime::class, new class($calls) implements AgentRuntime
    {
        public function __construct(private array $calls) {}

        public function name(): string
        {
            return 'laravel-ai';
        }

        public function available(): bool
        {
            return true;
        }

        public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
        {
            return $this->run($agent, $message);
        }

        public function run(Agent $agent, string $input, ?StepRun $step = null): string
        {
            $context = new ToolContext($agent->factoryInstance, $agent, stepRun: $step);
            foreach ($this->calls as [$tool, $arguments]) {
                app(ToolExecutor::class)->execute(ToolRegistry::find($tool), $context, $arguments);
            }

            return 'done';
        }
    });
}

test('a cron-started run can call only the tools enabled for its agent', function () {
    $factory = teamFactory(User::factory()->create());
    $lead = $factory->lead();
    $lead->tools()->sync([ToolDefinition::where('name', 'list_work_items')->value('id') => ['enabled' => true]]);
    $job = $factory->cronJobs()->create(['name' => 'Nightly', 'schedule' => '* * * * *', 'prompt' => 'Tidy up', 'enabled' => true]);
    toolCallingRuntime([['list_work_items', []], ['write_page', ['title' => 'Planted', 'html' => '<p>x</p>']]]);

    expect(app(CronRunner::class)->fire($job, now()->format('Y-m-d H:i')))->toBeTrue();

    $calls = ToolCall::query()->where('agent_id', $lead->id)->whereNotNull('step_run_id')->whereNull('user_id')->pluck('status', 'tool');
    expect($calls['list_work_items'])->toBe('completed')
        ->and($calls['write_page'])->toBe('denied')
        ->and(FactoryInstance::find($factory->id)->pages()->where('title', 'Planted')->exists())->toBeFalse();
});
