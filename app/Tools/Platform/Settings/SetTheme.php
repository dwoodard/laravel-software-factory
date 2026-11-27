<?php

namespace App\Tools\Platform\Settings;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/** Changes the agent's own color theme, which the workspace shows while a person has that agent open. */
final class SetTheme implements FactoryTool
{
    public static function name(): string
    {
        return 'set_theme';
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
        return 'Set your own color theme. The workspace shows it while a person has you open, so they can tell you from the other agents. Use this when asked to change the theme.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['theme' => $schema->string()->enum(FactoryOperations::THEMES)->description('The theme to apply.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['theme' => ['required', Rule::in(FactoryOperations::THEMES)]];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        FactoryOperations::for($context->factory)->themeSet(Actor::agent($context->agent), $input['theme']);

        return ['theme' => $input['theme']];
    }
}
