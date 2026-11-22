<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Activity;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** One turn of a conversation. The SDK stores the messages, this job tracks the turn state. */
class ReplyToConversation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /**
     * @param  list<string>  $images  paths of attached pictures on the private disk
     * @param  bool  $handoff  true when the team lead sent this message, so the answer is reported to the lead's conversation
     */
    public function __construct(public string $conversationId, public int $userId, public string $message, public array $images = [], public bool $handoff = false) {}

    public function handle(AgentRuntimeRegistry $runtimes): void
    {
        $conversation = Conversation::query()->with('agent')->findOrFail($this->conversationId);

        try {
            $agent = $conversation->agent ?? throw new \RuntimeException('The conversation has no agent.');
            $runtimes->for($agent->runtime)->reply($agent, $conversation->id, User::query()->findOrFail($this->userId), $this->message, $this->images);

            $conversation->update(['turn_status' => 'idle', 'pending_input' => null, 'turn_error' => null]);
            Activity::record($conversation->factoryInstance, 'conversation.replied', 'The agent replied', null, "conversation:{$conversation->id}");
        } catch (Throwable $e) {
            $conversation->update(['turn_status' => 'failed', 'pending_input' => null, 'turn_error' => $e->getMessage()]);
            Activity::record($conversation->factoryInstance, 'conversation.failed', 'The agent could not answer: '.$e->getMessage(), null, "conversation:{$conversation->id}");
        }

        // Either way the lead hears back, so a failed member never leaves the lead waiting.
        if ($this->handoff && $conversation->parent_conversation_id) {
            ReportToLead::dispatch($conversation->id, $this->userId);
        }
    }
}
