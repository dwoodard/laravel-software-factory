<?php

namespace App\Tools\Platform\Preferences;

use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists the preferences written down for this factory. */
final class ReadUserPreferences implements FactoryTool
{
    public static function name(): string
    {
        return 'read_user_preferences';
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
        return 'List the preferences written down for this factory, each with its id.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $ops = FactoryOperations::for($context->factory);

        return ['preferences' => $ops->preferences()->map(fn ($p) => ['id' => $p->id, 'text' => $p->text, 'by' => $p->created_by])->all()];
    }
}
