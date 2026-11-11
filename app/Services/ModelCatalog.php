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

    /** @return list<array{name: string, local: bool, configured: bool, models: list<array{id: string, tools: bool|null}>}> */
    public function all(bool $refresh = false): array
    {
        $providers = [];

        foreach (array_map(strval(...), array_keys(config('ai.providers'))) as $name) {
            $driver = config("ai.providers.{$name}.driver");

            if (! in_array($driver, ['ollama', 'anthropic', 'gemini', ...array_keys(self::COMPATIBLE)], true)) {
                continue;
            }

            $configured = $driver === 'ollama' ? filled(config("ai.providers.{$name}.url")) : filled(config("ai.providers.{$name}.key"));
            $key = "lsf.models.{$name}";
            $refresh && Cache::forget($key);

            $providers[] = [
                'name' => $name,
                'local' => $driver === 'ollama',
                'configured' => $configured,
                'models' => $configured ? Cache::remember($key, now()->addMinutes(10), fn () => $this->fetch($name, $driver)) : [],
            ];
        }

        return $providers;
    }

    /** @return list<array{id: string, tools: bool|null}> */
    private function fetch(string $name, string $driver): array
    {
        try {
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

        return array_map(fn (string $id) => ['id' => $id, 'tools' => $driver === 'ollama' ? $this->capabilities->supportsTools($name, $id) : null], $ids);
    }

    private function skipped(string $id): bool
    {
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
