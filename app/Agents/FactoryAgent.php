<?php

namespace App\Agents;

use App\Models\Agent as AgentRecord;
use App\Services\ModelCapabilities;
use App\Tools\AgentToolAdapter;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

/**
 * The SDK agent behind a factory conversation. It is built from the stored agent record
 * (instructions, provider, model) and remembers its messages through the SDK's conversation store.
 */
// Local models can take longer than the SDK's 60 second default on later steps of a tool loop.
#[Timeout(240)]
class FactoryAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    public function __construct(private readonly AgentRecord $record, private readonly ?ToolContext $context = null) {}

    public function instructions(): string
    {
        return (string) $this->record->instructions;
    }

    /**
     * Only tools that are approved and enabled for this agent are offered. The executor checks again on every call.
     *
     * @return list<AgentToolAdapter>
     */
    public function tools(): iterable
    {
        // A model that cannot call tools gets none, so the conversation still works.
        if (! $this->context || ! app(ModelCapabilities::class)->supportsTools($this->record->provider, $this->record->model)) {
            return [];
        }

        $names = $this->record->tools()->wherePivot('enabled', true)->where('approved', true)->pluck('name');
        // A subagent is only offered the tools it was handed. The executor checks again on every call.
        if ($run = $this->context->subagentRun) {
            $names = $names->intersect($run->tools);
        }
        $executor = app(ToolExecutor::class);

        return array_values($names->map(fn (string $name) => ToolRegistry::find($name))->filter()
            ->map(fn ($tool) => new AgentToolAdapter($tool, $this->context, $executor))->all());
    }
}
