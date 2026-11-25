<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\ToolCall;
use App\Models\User;
use App\Operations\TeamRooms;
use App\Services\Activity;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\Compaction;
use App\Workspaces\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One turn of a conversation. The SDK stores the messages, this job tracks the turn state. */
class ReplyToConversation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /**
     * @param  list<string>  $images  paths of attached pictures on the private disk
     */
    public function __construct(public string $conversationId, public int $userId, public string $message, public array $images = []) {}

    /**
     * A local model sometimes writes a tool call its server cannot read. The raw error says nothing a person can act on,
     * and it hides that the tools the agent had already called in this turn did run. So it is said in plain words.
     */
    private function explain(Throwable $e, Conversation $conversation): string
    {
        if (! str_contains($e->getMessage(), 'Failed to parse tool call')) {
            return $e->getMessage();
        }

        $done = ToolCall::query()->where('conversation_id', $conversation->id)->where('status', 'completed')->where('created_at', '>=', $conversation->updated_at)
            ->orderBy('id')->pluck('tool')->unique()->implode(', ');

        return 'The model wrote a tool call its server could not read, so this answer stopped early.'
            .($done !== '' ? " What it had already done still stands: {$done}. Anything sent to the team was sent, and the answers will arrive here." : ' Nothing was changed.')
            .' Send your message again if something is missing.';
    }

    public function handle(AgentRuntimeRegistry $runtimes): void
    {
        $conversation = Conversation::query()->with('agent')->findOrFail($this->conversationId);
        try {
            $agent = $conversation->agent ?? throw new \RuntimeException('The conversation has no agent.');
            // The agent reads a copy of the project's code, so a turn starts by making sure that copy is not days behind.
            Workspace::refresh($conversation->factoryInstance->project);
            // Past the second threshold the answer waits for the summary, so the request still fits the window.
            if (Compaction::due($conversation, $agent) === 'force') {
                try {
                    app(Compaction::class)->compact($conversation) && Activity::record($conversation->factoryInstance, 'conversation.compacted', 'Older messages were summarized to make room', null, "conversation:{$conversation->id}");
                } catch (Throwable $e) {
                    Log::warning('A conversation could not be compacted before its answer: '.$e->getMessage(), ['conversation' => $conversation->id]);
                }
            }
            $runtimes->for($agent->runtime)->reply($agent, $conversation->id, User::query()->findOrFail($this->userId), $this->message, $this->images);

            $conversation->update(['turn_status' => 'idle', 'pending_input' => null, 'turn_error' => null]);
            Activity::record($conversation->factoryInstance, 'conversation.replied', 'The agent replied', null, "conversation:{$conversation->id}");
            // Past the first threshold the summary is written in the background, while the person can keep going.
            Compaction::due($conversation->refresh(), $agent) !== null && CompactConversation::dispatch($conversation->id);
        } catch (Throwable $e) {
            $conversation->update(['turn_status' => 'failed', 'pending_input' => null, 'turn_error' => $this->explain($e, $conversation)]);
            Activity::record($conversation->factoryInstance, 'conversation.failed', 'The agent could not answer: '.$e->getMessage(), null, "conversation:{$conversation->id}");
        }

        // A member that could not answer what a team conversation asked of it says so there, so nobody waits for it for good.
        $conversation->turn_status === 'failed' && TeamRooms::for($conversation->factoryInstance)->tellFailure($conversation, (string) $conversation->turn_error);
    }
}
