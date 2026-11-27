<?php

namespace App\Agents;

use App\Models\Agent as AgentRecord;
use App\Models\Conversation;
use App\Models\Preference;
use App\Operations\Collections;
use App\Pipeline\PipelineTools;
use App\Services\ModelCapabilities;
use App\Tools\AgentToolAdapter;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\ConversationStore;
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
        // A subagent is a one-off borrowing the record. It is not on the team, so it is told nothing about it.
        if ($this->context?->subagentRun || ! $this->record->exists) {
            return (string) $this->record->instructions;
        }

        return trim(implode("\n\n", array_filter(array_column(self::sections($this->record, $this->context?->conversation), 'text'))));
    }

    /**
     * Everything an agent is told before the conversation, in order, as the Prompt tab shows it: its own prompt, its
     * place on the team, the factory's preferences, and the summary of a conversation that was compacted.
     *
     * @return list<array{key: string, title: string, source: string, text: string}>
     */
    public static function sections(AgentRecord $record, ?Conversation $conversation = null): array
    {
        $preferences = Preference::query()->where('factory_id', $record->factory_id)->orderBy('id')->pluck('text');
        $summary = $conversation ? (string) Conversation::query()->whereKey($conversation->id)->value('summary') : '';

        return array_values(array_filter([
            ['key' => 'custom', 'title' => 'System prompt', 'source' => 'Yours to edit', 'text' => trim((string) $record->instructions)],
            ['key' => 'team', 'title' => 'Team', 'source' => 'Built from the team as it is now', 'text' => $record->teamRules()],
            ['key' => 'spec', 'title' => 'Writing a spec', 'source' => 'From resources/prompts/spec.md, for an agent with draft_spec', 'text' => $record->specRules()],
            ['key' => 'worktrees', 'title' => 'Worktrees', 'source' => 'From resources/prompts/worktrees.md, for an agent with the Worktrees harness', 'text' => $record->worktreeRules()],
            ['key' => 'conversation', 'title' => 'Conversation prompt', 'source' => 'From Settings, Convo Prompt', 'text' => $record->conversationRules()],
            ['key' => 'preferences', 'title' => 'Preferences', 'source' => 'From Settings, Preferences', 'text' => $preferences->isEmpty() ? '' : "How the people here like things done. Follow these unless the person says otherwise in this conversation:\n".$preferences->map(fn (string $p) => "- {$p}")->implode("\n")],
            ['key' => 'collections', 'title' => 'Collections', 'source' => "From the factory's blueprint", 'text' => Collections::promptNote($record->factory_id)],
            ['key' => 'summary', 'title' => 'Conversation summary', 'source' => 'Written when this conversation was compacted', 'text' => $summary === '' ? '' : "Summary of the earlier part of this conversation, which you no longer see word for word:\n{$summary}"],
        ], fn (array $section) => $section['key'] === 'custom' || $section['text'] !== ''));
    }

    /**
     * The conversation so far, as the model is given it. After a compaction that is only the messages since: the
     * summary of the older ones is in the prompt.
     */
    public function messages(): iterable
    {
        if (! $this->conversationId) {
            return [];
        }

        $through = Conversation::query()->whereKey($this->conversationId)->value('compacted_through');
        $limit = $this->maxConversationMessages();
        if ($through) {
            $limit = min($limit, DB::table('agent_conversation_messages')->where('conversation_id', $this->conversationId)->where('id', '>', $through)->count());
        }

        return $limit < 1 ? [] : resolve(ConversationStore::class)->getLatestConversationMessages($this->conversationId, $limit)->all();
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
        // A pipeline step is only offered its duty's tools.
        $step = $this->context->stepRun;
        $names = $names->filter(fn (string $name) => PipelineTools::allows($name, $step));
        $executor = app(ToolExecutor::class);

        return array_values($names->map(fn (string $name) => ToolRegistry::find($name, $this->context->factory))->filter()
            ->map(fn ($tool) => new AgentToolAdapter($tool, $this->context, $executor))->all());
    }
}
