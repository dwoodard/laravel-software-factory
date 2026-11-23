<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Services\Activity;
use App\Services\Compaction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Summarizes a conversation that has passed its first threshold, in the background, while the agent can keep working. */
class CompactConversation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public string $conversationId) {}

    public function handle(Compaction $compaction): void
    {
        $conversation = Conversation::query()->with('agent')->find($this->conversationId);
        if (! $conversation?->agent || Compaction::due($conversation, $conversation->agent) === null) {
            return;
        }

        try {
            $compaction->compact($conversation) && Activity::record($conversation->factoryInstance, 'conversation.compacted', 'Older messages were summarized to make room', null, "conversation:{$conversation->id}");
        } catch (Throwable $e) {
            Log::warning('A conversation could not be compacted: '.$e->getMessage(), ['conversation' => $conversation->id]);
        }
    }
}
