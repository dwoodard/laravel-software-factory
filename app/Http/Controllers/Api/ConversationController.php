<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Factories\FactoryController;
use App\Models\Conversation;
use App\Models\FactoryInstance;
use App\Models\ToolCall;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Talk to a factory's agent from a client that holds no state, such as the factory CLI or Claude Code. */
class ConversationController extends Controller
{
    /** Send a message, starting a conversation when none is given. The answer arrives later: poll the conversation. */
    public function ask(Request $request, FactoryInstance $factory): JsonResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['message' => ['required', 'string', 'max:8000'], 'conversation' => ['sometimes', 'nullable', 'string']]);
        $ops = FactoryOperations::for($factory);
        $actor = Actor::human($request->user());

        try {
            $conversation = ! empty($data['conversation'])
                ? $factory->conversations()->whereKey($data['conversation'])->firstOrFail()
                : $ops->conversationStart($actor);
            $ops->conversationSend($actor, $conversation, $data['message']);
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['conversation' => $conversation->id], 202);
    }

    /** The conversation so far, and whether the agent is still answering. */
    public function show(Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $tools = ToolCall::query()->where('conversation_id', $conversation->id)->orderBy('id')->limit(50)
            ->get(['tool', 'status', 'input', 'error', 'duration_ms'])->map(fn (ToolCall $c) => ['tool' => $c->tool, 'status' => $c->status, 'input' => $c->input, 'error' => $c->error]);

        return response()->json(['data' => FactoryController::conversationPayload($conversation) + ['tool_calls' => $tools]]);
    }
}
