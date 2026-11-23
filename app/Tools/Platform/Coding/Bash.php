<?php

namespace App\Tools\Platform\Coding;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Runs one shell command in the factory's working copy, after a person approves that exact command. */
final class Bash implements FactoryTool
{
    public static function name(): string
    {
        return 'bash';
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
        return 'Run one shell command in this factory\'s working copy, such as a test run, a linter or git diff. A person must approve each exact command first: when the result says approval is required, tell the person the command and why, then call this again with the same command once they have approved. It runs without the server\'s keys or settings, and stops after the timeout.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'command' => $schema->string()->description('The command, as you would type it in a shell at the top of the project.')->required(),
            'timeout_seconds' => $schema->integer()->description('Stop the command after this many seconds (120 by default, 600 at most).'),
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['command' => ['required', 'string', 'max:2000'], 'timeout_seconds' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:600']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        return FactoryOperations::for($context->factory)->codeRun(Actor::agent($context->agent), (string) $input['command'], (int) ($input['timeout_seconds'] ?? 120));
    }
}
