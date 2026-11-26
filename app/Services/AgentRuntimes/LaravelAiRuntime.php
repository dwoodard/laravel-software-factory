<?php

namespace App\Services\AgentRuntimes;

use App\Agents\FactoryAgent;
use App\Contracts\AgentRuntime;
use App\Contracts\SubagentRuntime;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\StepRun;
use App\Models\SubagentRun;
use App\Models\User;
use App\Services\ImageUploads;
use App\Services\ModelLoading\ModelLoaders;
use App\Support\MessagePresenter;
use App\Tools\ToolContext;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Models\ConversationMessage;
use RuntimeException;
use Throwable;

/**
 * Single-shot execution through the Laravel AI SDK. It is not durable by itself:
 * durability comes from the workflow run and step rows the caller persists.
 */
final class LaravelAiRuntime implements AgentRuntime, SubagentRuntime
{
    /** Added to a subagent's instructions. A model asked for something its tools cannot do tends to make the answer up. */
    private const SUBAGENT_RULES = 'You are a subagent doing one task. Use your tools to do it. Report only what your tools actually returned, and never invent results, command output or data. If your tools cannot do the task, say exactly that and stop.';

    /** Load a local model first so its progress can be shown. If that cannot be done for any reason, the message still goes ahead. */
    private function ensureLoaded(string $provider, ?string $model): void
    {
        try {
            app(ModelLoaders::class)->ensureLoaded($provider, $model);
        } catch (Throwable $e) {
            Log::warning('Model loading was skipped: '.$e->getMessage());
        }
    }

    public function name(): string
    {
        return 'laravel-ai';
    }

    public function available(): bool
    {
        return $this->configured((string) config('factory.default_provider'));
    }

    /** Local providers such as Ollama have no API key, so they only need a URL. */
    private function configured(string $provider): bool
    {
        return config("ai.providers.{$provider}.driver") === 'ollama'
            ? filled(config("ai.providers.{$provider}.url"))
            : filled(config("ai.providers.{$provider}.key"));
    }

    public function run(Agent $agent, string $input, ?StepRun $step = null): string
    {
        $provider = $agent->provider ?: config('factory.default_provider');

        if (! $this->configured($provider)) {
            throw new RuntimeException("AI provider [{$provider}] is not configured.");
        }

        $this->ensureLoaded($provider, $agent->model ?: config('factory.default_model'));

        // A run gets the same tools, through the same checks, as a conversation. It has no conversation or person attached.
        $response = (new RetriesTransientErrors)->run(fn () => (new FactoryAgent($agent, new ToolContext($agent->factoryInstance, $agent, stepRun: $step)))->prompt(
            $input,
            provider: $provider,
            model: $agent->model ?: config('factory.default_model'),
        ), $agent);
        // What the step cost, kept on it so a run can be held to its budget.
        $step && $step->update(['input' => [...(array) $step->input, 'usage' => ['input_tokens' => $response->usage->inputTokens, 'output_tokens' => $response->usage->outputTokens]]]);

        return MessagePresenter::stripLeak((string) $response);
    }

    /**
     * The subagent borrows its parent agent's record for the provider, model and tool permissions, with the run's own
     * instructions and model laid over it in memory only. Nothing is saved to the agent.
     */
    public function runSubagent(SubagentRun $run): string
    {
        // A run started by an agent runs as that agent. If it was deleted, the tools were checked against it, so do not run as another.
        if ($run->parent_agent_id === null && str_starts_with($run->spawned_by, 'agent:')) {
            throw new RuntimeException('The agent that started this subagent no longer exists.');
        }
        $agent = ($run->parentAgent ?? $run->factoryInstance->lead()) ?? throw new RuntimeException('This factory has no agent to run the subagent as.');
        $agent->instructions = trim(($run->instructions ?: $agent->instructions)."\n\n".self::SUBAGENT_RULES);
        $agent->model = $run->model ?: $agent->model;
        $provider = $agent->provider ?: config('factory.default_provider');

        if (! $this->configured($provider)) {
            throw new RuntimeException("AI provider [{$provider}] is not configured.");
        }

        $this->ensureLoaded($provider, $agent->model ?: config('factory.default_model'));

        $context = new ToolContext($run->factoryInstance, $agent, null, null, $run);
        $response = (new RetriesTransientErrors)->run(fn () => (new FactoryAgent($agent, $context))->prompt(
            $run->prompt,
            provider: $provider,
            model: $agent->model ?: config('factory.default_model'),
        ), $agent, null, $run->id);

        return MessagePresenter::stripLeak((string) $response);
    }

    public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
    {
        $provider = $agent->provider ?: config('factory.default_provider');

        if (! $this->configured($provider)) {
            throw new RuntimeException("AI provider [{$provider}] is not configured.");
        }

        $this->ensureLoaded($provider, $agent->model ?: config('factory.default_model'));

        $context = new ToolContext($agent->factoryInstance, $agent, Conversation::query()->find($conversationId), $user);

        $ask = fn (string $text) => (new FactoryAgent($agent, $context))->continue($conversationId, as: $user)->prompt(
            $text,
            attachments: array_map(fn (string $path) => Image::fromPath(ImageUploads::absolute($path)), $images),
            provider: $provider,
            model: $agent->model ?: config('factory.default_model'),
        );
        // If the model writes a tool call that cannot be read after it has already changed something, it is told what ran and carries on.
        $response = (new RetriesTransientErrors)->run(fn () => $ask($message), $agent, $conversationId, carryOn: fn (string $note) => $ask($message."\n\n".$note));

        // Remember which provider and model wrote the reply, so usage can be reported by them later.
        ConversationMessage::query()->where('conversation_id', $conversationId)->where('role', 'assistant')->orderByDesc('created_at')->orderByDesc('id')->first()
            ?->update(['meta' => ['provider' => $provider, 'model' => $agent->model ?: config('factory.default_model')]]);

        return (string) $response;
    }
}
