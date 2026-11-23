<?php

namespace App\Tools\Platform\Preferences;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Rewrites one preference. */
final class UpdateUserPreference implements FactoryTool
{
    public static function name(): string
    {
        return 'update_user_preference';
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
        return 'Rewrite one preference when the person changes their mind about it.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The id of the preference, from read_user_preferences.')->required(), 'text' => $schema->string()->description('The preference in one plain sentence, such as "Keep pages short, with a summary first".')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer'], 'text' => ['required', 'string', 'max:500']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $p = $ops->preferenceUpdate(Actor::agent($context->agent), $ops->preferenceFind((int) $input['id']), $input['text']);

        return ['id' => $p->id, 'text' => $p->text];
    }
}
