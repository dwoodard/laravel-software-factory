<?php

use App\Jobs\ReplyToConversation;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Models\Project;
use App\Models\ToolCall;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

function askableFactory(User $user): FactoryInstance
{
    $factory = FactoryInstance::factory()->for(grant(Project::factory()->create(), $user), 'project')->create();
    Agent::factory()->for($factory, 'factoryInstance')->create();

    return $factory;
}

test('a client asks the factory agent, continues the conversation, and reads the answer state with the tools used', function () {
    Queue::fake();
    $me = User::factory()->create();
    $factory = askableFactory($me);
    Sanctum::actingAs($me, ['*']);

    $id = $this->postJson("/api/v1/factories/{$factory->id}/ask", ['message' => 'What is in app/?'])->assertStatus(202)->json('conversation');
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => $job->conversationId === $id);

    // Still answering: a second message is refused instead of piling up.
    $this->postJson("/api/v1/factories/{$factory->id}/ask", ['message' => 'again', 'conversation' => $id])->assertStatus(422);

    ToolCall::query()->create(['factory_id' => $factory->id, 'agent_id' => $factory->agents()->first()->id, 'conversation_id' => $id, 'user_id' => $me->id, 'tool' => 'list_files', 'status' => 'completed', 'input' => ['path' => 'app']]);
    $this->getJson("/api/v1/conversations/{$id}")->assertOk()
        ->assertJsonPath('data.turn_status', 'thinking')->assertJsonPath('data.pending_input', 'What is in app/?')
        ->assertJsonPath('data.tool_calls.0.tool', 'list_files');
});

test('only people who can see the factory can ask it or read its conversations', function () {
    Queue::fake();
    $owner = User::factory()->create();
    $factory = askableFactory($owner);
    Sanctum::actingAs($owner, ['*']);
    $id = $this->postJson("/api/v1/factories/{$factory->id}/ask", ['message' => 'hi'])->json('conversation');

    Sanctum::actingAs(User::factory()->create(), ['*']);
    $this->postJson("/api/v1/factories/{$factory->id}/ask", ['message' => 'hi'])->assertNotFound();
    $this->getJson("/api/v1/conversations/{$id}")->assertNotFound();
});
