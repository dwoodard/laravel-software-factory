<?php

namespace App\Tools\Platform\Team;

use App\Models\ToolCall;
use App\Operations\FactoryOperations;
use App\Support\MessagePresenter;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;

/** The lead reads what a member was asked, what it answered and which tools it really used. */
final class ReadMemberConversation implements FactoryTool
{
    /** Characters of message text returned in one call, shared by all messages, so it cannot flood a small context window. */
    private const BUDGET = 6000;

    public static function name(): string
    {
        return 'read_member_conversation';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function group(): string
    {
        return 'Team';
    }

    public function description(): string
    {
        return 'Read your latest conversation with a team member: the last messages, whether it is still working, and every tool it called. Use it to check that a member really did the work before you report its answer, or to catch up on where a handoff stands.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->string()->description('The handle of the member, from list_team.')->required()];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['member' => ['required', 'string', 'max:64']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(ToolContext $context, array $input): array
    {
        $member = FactoryOperations::for($context->factory)->teamFind($input['member']);

        // The handoff opened from this conversation first, otherwise the member's most recent one with the lead. A question from a teammate is not one of them.
        $handoffs = $context->factory->conversations()->where('agent_id', $member->id)->whereHas('parent', fn ($q) => $q->where('agent_id', $context->agent->id));
        $conversation = ($context->conversation ? (clone $handoffs)->where('parent_conversation_id', $context->conversation->id)->orderByDesc('updated_at')->first() : null)
            ?? $handoffs->orderByDesc('updated_at')->first();
        if (! $conversation) {
            return ['member' => $member->handle, 'conversation' => null, 'note' => 'You have not handed this member anything yet.'];
        }

        $messages = ConversationMessage::query()->where('conversation_id', $conversation->id)->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(6)->get()->reverse()->values();
        $each = (int) floor(self::BUDGET / max(1, $messages->count()));
        $calls = ToolCall::query()->where('conversation_id', $conversation->id)->orderBy('id')->limit(60)->get(['tool', 'status', 'input', 'error']);

        return [
            'member' => $member->handle, 'conversation' => $conversation->id, 'status' => $conversation->turn_status === 'thinking' ? 'working' : $conversation->turn_status,
            'error' => $conversation->turn_error,
            'messages' => $messages->map(fn (ConversationMessage $m) => ['from' => $m->role === 'user' ? 'you' : $member->handle, 'text' => Str::limit(MessagePresenter::stripLeak((string) $m->content), $each)])->all(),
            'tool_calls' => $calls->map(fn (ToolCall $c) => array_filter(['tool' => $c->tool, 'status' => $c->status, 'input' => Str::limit((string) json_encode($c->input), 160), 'error' => $c->error]))->all(),
            'note' => $calls->isEmpty() ? 'The member called no tools, so anything it said about the project is unchecked.' : null,
        ];
    }
}
