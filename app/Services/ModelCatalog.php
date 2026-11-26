<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The models each configured provider offers right now, for the model picker. Local Ollama is asked directly
 * (and each model's tool support is checked). Hosted providers are asked through their model-list endpoints.
 * Results are cached briefly and a failing provider simply lists nothing.
 */
class ModelCatalog
{
    /** OpenAI-compatible providers: where to ask. */
    private const COMPATIBLE = [
        'openai' => 'https://api.openai.com/v1',
        'groq' => 'https://api.groq.com/openai/v1',
        'openrouter' => 'https://openrouter.ai/api/v1',
        'mistral' => 'https://api.mistral.ai/v1',
        'xai' => 'https://api.x.ai/v1',
        'deepseek' => 'https://api.deepseek.com/v1',
    ];

    /** Model ids that are not for chat. */
    private const SKIP = ['embed', 'whisper', 'tts', 'guard', 'moderation', 'transcribe', 'dall-e', 'image', 'rerank', 'orpheus'];

    public function __construct(private ModelCapabilities $capabilities) {}

    /** A provider that runs on this machine (Ollama, LM Studio), so its tokens cost nothing. */
    public function isLocal(string $provider): bool
    {
        return config("ai.providers.{$provider}.driver") === 'ollama' || $this->isLmStudio($provider);
    }

    /** @return list<array{name: string, local: bool, configured: bool, models: list<array<string, mixed>>}> */
    public function all(bool $refresh = false): array
    {
        $providers = [];

        foreach (array_map(strval(...), array_keys(config('ai.providers'))) as $name) {
            $driver = config("ai.providers.{$name}.driver");

            if (! in_array($driver, ['ollama', 'anthropic', 'gemini', ...array_keys(self::COMPATIBLE)], true)) {
                continue;
            }

            $configured = $driver === 'ollama' ? filled(config("ai.providers.{$name}.url")) : filled(config("ai.providers.{$name}.key"));
            $refresh && Cache::forget("factory.models.{$name}");

            $providers[] = [
                'name' => $name,
                'local' => $driver === 'ollama' || $this->isLmStudio($name),
                'configured' => $configured,
                'models' => $configured ? $this->cached($name, (string) $driver) : [],
            ];
        }

        return $providers;
    }

    /** @return list<array<string, mixed>> */
    private function cached(string $name, string $driver): array
    {
        return Cache::remember("factory.models.{$name}", now()->addMinutes($driver === 'ollama' || $this->isLmStudio($name) ? 1 : 10), fn () => $this->fetch($name, $driver));
    }

    /** Whether the provider itself lists this model. */
    public function has(string $provider, string $model): bool
    {
        $driver = config("ai.providers.{$provider}.driver");

        return $driver && collect($this->cached($provider, (string) $driver))->contains('id', $model);
    }

    /** True or false when the provider says whether this model can see pictures, null when it does not say. */
    public function visionOf(string $provider, ?string $model): ?bool
    {
        $driver = config("ai.providers.{$provider}.driver");
        if (! $driver || ! $model) {
            return null;
        }

        $entry = collect($this->cached($provider, (string) $driver))->firstWhere('id', $model);

        return is_array($entry) ? ($entry['vision'] ?? null) : null;
    }

    private function isLmStudio(string $name): bool
    {
        return config("ai.providers.{$name}.catalog") === 'lmstudio';
    }

    /**
     * LM Studio's own list says which models see images, call tools, how much they can read and which are loaded now.
     *
     * @return list<array<string, mixed>>
     */
    private function lmStudio(string $name): array
    {
        $base = (string) preg_replace('#/v1/?$#', '', rtrim((string) config("ai.providers.{$name}.url"), '/'));
        $models = [];

        foreach (Http::timeout(3)->get("{$base}/api/v0/models")->json('data') ?? [] as $row) {
            if (($row['type'] ?? '') === 'embeddings') {
                continue;
            }
            $models[] = [
                'id' => (string) $row['id'], 'tools' => in_array('tool_use', (array) ($row['capabilities'] ?? []), true), 'vision' => ($row['type'] ?? '') === 'vlm',
                'context' => isset($row['max_context_length']) ? (int) $row['max_context_length'] : null, 'loaded' => ($row['state'] ?? null) === 'loaded',
            ];
        }
        usort($models, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return $models;
    }

    /** @return list<array<string, mixed>> */
    private function fetch(string $name, string $driver): array
    {
        try {
            if ($this->isLmStudio($name)) {
                return $this->lmStudio($name);
            }

            $ids = match (true) {
                $driver === 'ollama' => $this->ollama($name),
                $driver === 'gemini' => $this->gemini($name),
                $driver === 'anthropic' => $this->anthropic($name),
                default => $this->compatible($name, $driver),
            };
        } catch (\Throwable) {
            return [];
        }

        $ids = array_values(array_unique(array_filter($ids, fn (string $id) => ! $this->skipped($id))));
        sort($ids);

        return array_map(fn (string $id) => [
            'id' => $id, 'tools' => $driver === 'ollama' ? $this->capabilities->supportsTools($name, $id) : null,
            'vision' => $this->capabilities->supportsVision($name, $id), 'context' => null, 'loaded' => null,
        ], $ids);
    }

    private function skipped(string $id): bool
    {
        // A batch variant (OpenRouter's ":batch") answers only through a batch endpoint, never in a chat.
        if (str_ends_with(strtolower($id), ':batch')) {
            return true;
        }
        foreach (self::SKIP as $word) {
            if (str_contains(strtolower($id), $word)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function ollama(string $name): array
    {
        $tags = Http::timeout(3)->get(rtrim((string) config("ai.providers.{$name}.url"), '/').'/api/tags')->json('models') ?? [];

        // Hosted Ollama models (names with "cloud") are left out. They are not local and may cost money.
        return array_values(array_filter(array_column($tags, 'name'), fn ($m) => ! str_contains($m, 'cloud')));
    }

    /** @return list<string> */
    private function compatible(string $name, string $driver): array
    {
        $base = rtrim((string) (config("ai.providers.{$name}.url") ?: self::COMPATIBLE[$driver]), '/');

        return array_column(Http::timeout(5)->withToken((string) config("ai.providers.{$name}.key"))->get("{$base}/models")->json('data') ?? [], 'id');
    }

    /** @return list<string> */
    private function gemini(string $name): array
    {
        $base = rtrim((string) config("ai.providers.{$name}.url"), '/');
        $models = Http::timeout(5)->get("{$base}/models", ['key' => config("ai.providers.{$name}.key"), 'pageSize' => 200])->json('models') ?? [];

        return array_values(array_map(
            fn ($m) => preg_replace('#^models/#', '', $m['name']),
            array_filter($models, fn ($m) => in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)),
        ));
    }

    /** @return list<string> */
    private function anthropic(string $name): array
    {
        $base = rtrim((string) config("ai.providers.{$name}.url"), '/');
        $response = Http::timeout(5)->withHeaders(['x-api-key' => (string) config("ai.providers.{$name}.key"), 'anthropic-version' => '2023-06-01'])->get("{$base}/models");

        return array_column($response->json('data') ?? [], 'id');
    }
}
