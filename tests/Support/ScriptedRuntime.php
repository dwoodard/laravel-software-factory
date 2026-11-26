<?php

namespace Tests\Support;

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\StepRun;
use App\Models\User;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Closure;
use RuntimeException;

/**
 * A runtime for tests. Each step key has a script: tool calls to make, through the real ToolExecutor so permissions,
 * recording and validation all apply, then the text to answer with. A step with no script fails the test.
 */
final class ScriptedRuntime implements AgentRuntime
{
    /** @var array<string, string> the prompt each step was given */
    public array $prompts = [];

    /** @var array<string, list<array<string, mixed>>> what each tool call returned */
    public array $results = [];

    /** @param  array<string, array{calls?: list<array{0: string, 1?: array<string, mixed>}>, text?: string}|Closure(Agent, StepRun): string>  $script */
    public function __construct(private array $script, private string $runtime = 'claude-cli') {}

    public function name(): string
    {
        return $this->runtime;
    }

    public function available(): bool
    {
        return true;
    }

    public function run(Agent $agent, string $input, ?StepRun $step = null): string
    {
        $key = $step?->step_key ?? throw new RuntimeException('The scripted runtime only runs workflow steps.');
        $this->prompts[$key] = $input;
        $script = $this->script[$key] ?? throw new RuntimeException("No script for step {$key}.");
        if ($script instanceof Closure) {
            return $script($agent, $step);
        }

        $context = new ToolContext($agent->factoryInstance, $agent, stepRun: $step);
        foreach ($script['calls'] ?? [] as $call) {
            $this->results[$key][] = app(ToolExecutor::class)->execute(ToolRegistry::find($call[0]) ?? throw new RuntimeException("No tool {$call[0]}."), $context, $call[1] ?? []);
        }

        return $script['text'] ?? 'Done.';
    }

    public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
    {
        throw new RuntimeException('The scripted runtime does not hold conversations.');
    }
}
