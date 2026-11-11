<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use Laravel\Ai\AnonymousAgent;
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
        return filled(config('ai.providers.'.config('lsf.default_provider').'.key'));
    }

    public function run(Agent $agent, string $input): string
    {
        $provider = $agent->provider ?: config('lsf.default_provider');

        if (! filled(config("ai.providers.{$provider}.key"))) {
            throw new RuntimeException("No API key configured for AI provider [{$provider}].");
        }

        $response = (new AnonymousAgent((string) $agent->instructions, [], []))->prompt(
            $input,
            provider: $provider,
            model: $agent->model ?: config('lsf.default_model'),
        );

        return (string) $response;
    }
}
