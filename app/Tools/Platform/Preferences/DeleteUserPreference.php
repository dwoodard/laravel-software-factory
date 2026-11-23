<?php

namespace App\Tools\Platform\Preferences;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Removes one preference. */
final class DeleteUserPreference implements FactoryTool
{
    public static function name(): string
    {
        return 'delete_user_preference';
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
        return 'Remove one preference when the person says it no longer holds.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The id of the preference, from read_user_preferences.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['id' => ['required', 'integer']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);
        $ops->preferenceDelete(Actor::agent($context->agent), $ops->preferenceFind((int) $input['id']));

        return ['deleted' => (int) $input['id']];
    }
}
