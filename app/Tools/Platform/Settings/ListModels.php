<?php

namespace App\Tools\Platform\Settings;

use App\Services\ModelCatalog;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists the models the agent can switch to, with what each can do. */
final class ListModels implements FactoryTool
{
    private const LIMIT = 40;

    public static function name(): string
    {
        return 'list_models';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Factory control';
    }

    public function description(): string
    {
        return 'List the models you can switch to, by provider. Each shows whether it can call tools or see images (null means unknown), its context size, and whether a local model is loaded now. Without a provider you get the local providers in full and a count for hosted ones. Switch with update_settings. A change applies from your next message, and loading a different local model takes time.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'provider' => $schema->string()->description('Only this provider, such as "lmstudio" or "ollama". Needed to see the models of a hosted provider.'),
            'vision' => $schema->boolean()->description('Only models known to see images.'),
            'tools' => $schema->boolean()->description('Only models known to call tools.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['provider' => ['sometimes', 'nullable', 'string', 'max:64'], 'vision' => ['sometimes', 'nullable', 'boolean'], 'tools' => ['sometimes', 'nullable', 'boolean']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $only = $input['provider'] ?? null;
        $providers = [];

        foreach (app(ModelCatalog::class)->all() as $provider) {
            if (! $provider['configured'] || ($only && $provider['name'] !== $only)) {
                continue;
            }

            $models = collect($provider['models'])
                ->when($input['vision'] ?? false, fn ($c) => $c->where('vision', true))
                ->when($input['tools'] ?? false, fn ($c) => $c->where('tools', true))
                ->values();

            $entry = ['name' => $provider['name'], 'local' => $provider['local'], 'model_count' => $models->count()];
            // Hosted providers can list hundreds of models, so they are listed only when asked for by name.
            if ($provider['local'] || $only) {
                $entry['models'] = $models->take(self::LIMIT)->all();
                $entry['truncated'] = $models->count() > self::LIMIT;
            }
            $providers[] = $entry;
        }

        return [
            'current' => ['provider' => $context->agent->provider ?: config('factory.default_provider'), 'model' => $context->agent->model ?: config('factory.default_model')],
            'providers' => $providers,
        ];
    }
}
