<?php

use App\Contracts\AgentRuntime;
use App\Jobs\ReplyToConversation;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\StepRun;
use App\Models\User;
use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use App\Services\AgentRuntimes\LaravelAiRuntime;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/** A runtime that answers with $text, or fails with $error, the way a model call would. */
function continuityRuntime(?string $text, ?string $error = null): AgentRuntime
{
    return new class($text, $error) implements AgentRuntime
    {
        public function __construct(private ?string $text, private ?string $error) {}

        public function name(): string
        {
            return 'laravel-ai';
        }

        public function available(): bool
        {
            return true;
        }

        public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
        {
            return $this->error ? throw new RuntimeException($this->error) : $this->text;
        }

        public function run(Agent $agent, string $input, ?StepRun $step = null): string
        {
            return $this->error ? throw new RuntimeException($this->error) : $this->text;
        }
    };
}

// Scenario (a): a turn's state lives in the database, so it finishes with no client connected and can be read afterwards.

test('a turn finishes with no client connected, and its answer state reads back through the API', function () {
    Queue::fake();
    $me = User::factory()->create();
    $factory = teamFactory($me);
    app()->instance(LaravelAiRuntime::class, continuityRuntime('Answered.'));
    Sanctum::actingAs($me, ['*']);

    $id = $this->postJson("/api/v1/factories/{$factory->id}/ask", ['message' => 'What is in app/?'])->assertStatus(202)->json('conversation');
    Queue::assertPushed(ReplyToConversation::class, fn ($job) => (string) $job->conversationId === (string) $id);

    // No request from any client from here on: the queued job runs on its own, as a worker does after the browser or CLI has gone.
    (new ReplyToConversation((string) $id, $me->id, 'What is in app/?'))->handle(app(AgentRuntimeRegistry::class));

    $this->getJson("/api/v1/conversations/{$id}")->assertOk()
        ->assertJsonPath('data.turn_status', 'idle')->assertJsonPath('data.pending_input', null);
    expect($factory->events()->where('kind', 'conversation.replied')->exists())->toBeTrue();
});

test('a turn that fails leaves the failure and its message in the database for a client to read later', function () {
    Queue::fake();
    $me = User::factory()->create();
    $factory = teamFactory($me);
    app()->instance(LaravelAiRuntime::class, continuityRuntime(null, 'The model is not reachable.'));
    Sanctum::actingAs($me, ['*']);

    $id = $this->postJson("/api/v1/factories/{$factory->id}/ask", ['message' => 'Hello'])->assertStatus(202)->json('conversation');
    (new ReplyToConversation((string) $id, $me->id, 'Hello'))->handle(app(AgentRuntimeRegistry::class));

    $this->getJson("/api/v1/conversations/{$id}")->assertOk()->assertJsonPath('data.turn_status', 'failed');
    expect(Conversation::query()->findOrFail($id))
        ->turn_status->toBe('failed')->turn_error->toBe('The model is not reachable.')->pending_input->toBeNull();
});

// Scenario (f): the same conversation, read through the API with a token and through the browser session.

test('the same finished conversation reads the same through the API and in the browser', function () {
    Queue::fake();
    $me = User::factory()->create();
    $factory = teamFactory($me);
    app()->instance(LaravelAiRuntime::class, continuityRuntime('Answered.'));
    Sanctum::actingAs($me, ['*']);

    $id = $this->postJson("/api/v1/factories/{$factory->id}/ask", ['message' => 'What is in app/?'])->assertStatus(202)->json('conversation');
    (new ReplyToConversation((string) $id, $me->id, 'What is in app/?'))->handle(app(AgentRuntimeRegistry::class));

    $api = $this->getJson("/api/v1/conversations/{$id}")->assertOk()->json('data');
    expect($api['turn_status'])->toBe('idle');

    $this->actingAs($me)->get("/factories/{$factory->uuid}?conversation={$id}")->assertInertia(fn ($page) => $page
        ->where('conversation.turn_status', $api['turn_status'])
        ->where('conversation.pending_input', $api['pending_input'] ?? null));
});
