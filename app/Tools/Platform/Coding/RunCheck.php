<?php

namespace App\Tools\Platform\Coding;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Runs one of the project's named checks in the factory's working copy, with no approval each time: the owner set the command. */
final class RunCheck implements FactoryTool
{
    public static function name(): string
    {
        return 'run_check';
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
        return 'Run one of this project\'s named checks in this factory\'s working copy, such as "setup" or "test". The command is fixed by the project\'s owner, so it needs no approval each time. Call list_checks to see the names. Run "setup" first in a working copy that has not been set up. It returns the exit code and the end of the output: report what failed and why, and never report a pass you did not get. It runs the code in the working copy, including changes you made. A check whose command starts with checkout: runs in the person\'s own checkout instead, with its settings, such as seeding the database or deploying to a device: run one only when the work calls for it, and say what it did. A file such a check writes to $FACTORY_COPY (such as a screenshot) lands in your own folder, where you can open it. A check whose command has {arg} needs arg, such as a test name for "test-filter"; any other check takes none.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The check, from list_checks, such as "test".')->required(),
            'arg' => $schema->string()->description('Only for a check whose command has {arg}: one word, such as a test name.'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:32'], 'arg' => ['nullable', 'string', 'max:120']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return FactoryOperations::forContext($context)->checkRun(Actor::agent($context->agent), (string) $input['name'], isset($input['arg']) ? (string) $input['arg'] : null);
    }
}
