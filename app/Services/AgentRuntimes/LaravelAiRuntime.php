<?php

namespace App\Services\AgentRuntimes;

use App\Agents\FactoryAgent;
use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\User;
use App\Services\ImageUploads;
use App\Support\MessagePresenter;
use App\Tools\ToolContext;
use Laravel\Ai\Files\Image;
use RuntimeException;

/**
 * Single-shot execution through the Laravel AI SDK. It is not durable by itself:
 * durability comes from the workflow run and step rows the caller persists.
 */
final class LaravelAiRuntime implements AgentRuntime
{
    public function name(): string
    {
        return 'laravel-ai';
    }

    public function available(): bool
    {
        return $this->configured((string) config('lsf.default_provider'));
    }

    /** Local providers such as Ollama have no API key, so they only need a URL. */
    private function configured(string $provider): bool
    {
        return config("ai.providers.{$provider}.driver") === 'ollama'
            ? filled(config("ai.providers.{$provider}.url"))
            : filled(config("ai.providers.{$provider}.key"));
    }

    public function run(Agent $agent, string $input): string
    {
        $provider = $agent->provider ?: config('lsf.default_provider');

        if (! $this->configured($provider)) {
            throw new RuntimeException("AI provider [{$provider}] is not configured.");
        }

        // A run gets the same tools, through the same checks, as a conversation. It has no conversation or person attached.
        $response = (new RetriesTransientErrors)->run(fn () => (new FactoryAgent($agent, new ToolContext($agent->factoryInstance, $agent)))->prompt(
            $input,
            provider: $provider,
            model: $agent->model ?: config('lsf.default_model'),
        ), $agent);

        return MessagePresenter::stripLeak((string) $response);
    }

    public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
    {
        $provider = $agent->provider ?: config('lsf.default_provider');

        if (! $this->configured($provider)) {
            throw new RuntimeException("AI provider [{$provider}] is not configured.");
        }

        $context = new ToolContext($agent->factoryInstance, $agent, Conversation::query()->find($conversationId), $user);

        $response = (new RetriesTransientErrors)->run(fn () => (new FactoryAgent($agent, $context))->continue($conversationId, as: $user)->prompt(
            $message,
            attachments: array_map(fn (string $path) => Image::fromPath(ImageUploads::absolute($path)), $images),
            provider: $provider,
            model: $agent->model ?: config('lsf.default_model'),
        ), $agent, $conversationId);

        return (string) $response;
    }
}
