<?php

namespace App\Tools\Platform\Coding;

use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Lists the named commands the project's owner has set, such as setup and test. */
final class ListChecks implements FactoryTool
{
    public static function name(): string
    {
        return 'list_checks';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Coding tools';
    }

    public function description(): string
    {
        return 'List the named checks this project has, such as "setup" (installs what the project needs) and "test" (runs its tests), with the exact command each one runs. Run one with run_check. When there are none, a project owner has not set any yet: say so, and use bash with a person\'s approval instead.';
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
        $checks = FactoryOperations::for($context->factory)->checks();

        return [
            'checks' => collect($checks)->map(fn (string $command, string $name): array => ['name' => $name, 'command' => $command])->values()->all(),
            'note' => $checks === [] ? 'No checks are set for this project. A project owner sets them in Settings, Commands.' : 'Run one with run_check. Run "setup" first in a new working copy, if there is one.',
        ];
    }
}
