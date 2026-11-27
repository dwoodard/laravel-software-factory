<?php

namespace App\Tools\Platform\Settings;

use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Reports the agent's own settings, the current theme and the themes available. */
final class GetSettings implements FactoryTool
{
    public static function name(): string
    {
        return 'get_settings';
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
        return 'Read your own settings: name, prompt, provider, model, reasoning, context thresholds, your color theme with the themes available, and the keyboard shortcuts (hotkeys) of the workspace. Call this when asked about a hotkey or shortcut.';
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
        return FactoryOperations::for($context->factory)->agentSettings($context->agent);
    }
}
