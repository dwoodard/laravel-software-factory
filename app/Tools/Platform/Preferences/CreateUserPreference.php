<?php

namespace App\Tools\Platform\Preferences;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Writes down how the person likes things done, so every agent of the factory is told from then on. */
final class CreateUserPreference implements FactoryTool
{
    public static function name(): string
    {
        return 'create_user_preference';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'User preferences';
    }

    public function description(): string
    {
        return 'Write down a lasting preference the person stated about how they like things done, such as a format, a tone or a habit. Every agent of this factory is told it from then on. Use it when the person says "always", "from now on" or "I prefer". Never for a one-off instruction, and never to store a secret.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['text' => $schema->string()->description('The preference in one plain sentence, such as "Keep pages short, with a summary first".')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['text' => ['required', 'string', 'max:500']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $p = $ops->preferenceCreate(Actor::agent($context->agent), $input['text']);

        return ['id' => $p->id, 'text' => $p->text];
    }
}
