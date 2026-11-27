<?php

namespace App\Tools\Platform\Identity;

use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** An agent reads or sets its own name. */
final class AgentIdentity implements FactoryTool
{
    public static function name(): string
    {
        return 'agent_identity';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Agent identity';
    }

    public function description(): string
    {
        return 'Read who you are here (your name, handle, role, lane and factory), or set your own name when the person asks you to. Leave name out to only read.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['name' => $schema->string()->description('Your new name. Leave out to only read.')];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['nullable', 'string', 'min:1', 'max:80']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $agent = $context->agent;
        if (filled($input['name'] ?? null)) {
            if ($context->subagentRun) {
                throw new \RuntimeException('A subagent cannot rename its agent.');
            }
            $agent = FactoryOperations::for($context->factory)->agentSettingsUpdate(Actor::agent($agent), $agent, ['name' => trim((string) $input['name'])]);
        }

        return ['name' => $agent->name, 'handle' => $agent->handle, 'role' => $agent->role, 'lane' => $agent->lane, 'factory' => $context->factory->name];
    }
}
