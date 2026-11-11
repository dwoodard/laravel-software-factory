<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\User;
use App\Services\ImageUploads;
use App\Workspaces\Workspace;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;
use RuntimeException;

/**
 * A runtime that drives a vendor's own agent CLI, signed in as the server user. That CLI has its own tools, which the
 * factory cannot check. So each subclass must start it read-only, and it runs inside the project's read-only checkout
 * (or an empty folder when the agent has no project) and never gets the factory's tools. Nothing here builds a command
 * from model output: arguments are fixed, and the prompt goes in on stdin.
 */
abstract class CliRuntime implements AgentRuntime
{
    /** The command a person runs in a terminal, as the server user, to sign this CLI in. */
    abstract public function signInCommand(): string;

    /**
     * The models this CLI offers, for the model picker. An empty list means the CLI could not say, and the picker falls back to typing.
     *
     * @return list<array{id: string, label: string}>
     */
    abstract public function models(): array;

    /** The config key under `lsf.` that holds this CLI's `binary` and `timeout_seconds`. */
    abstract protected function configKey(): string;

    /**
     * The full command. It must be read-only and must read the prompt from stdin.
     *
     * @param  list<string>  $images  absolute paths
     * @return list<string>
     */
    abstract protected function command(Agent $agent, ?string $session, array $images, bool $persist): array;

    /** @return array{text: string, session: ?string, usage: array<string, int>} */
    abstract protected function parse(string $output, bool $ok, string $stderr): array;

    /** The text sent on stdin. */
    protected function prompt(Agent $agent, string $message, ?string $session, array $images): string
    {
        return $message;
    }

    /**
     * The CLI to run. A bare name is looked for on PATH and in the places these CLIs install to, because the web server's PATH is
     * often shorter than a terminal's (php-fpm does not see ~/.local/bin). A configured full path is used as it is.
     */
    /** The CLI's name as configured, which is what a person types in a terminal. */
    final protected function cliName(): string
    {
        return (string) config("lsf.{$this->configKey()}.binary");
    }

    final protected function binary(): string
    {
        $name = $this->cliName();

        if ($name === '' || str_contains($name, '/')) {
            return $name;
        }

        $home = (string) (getenv('HOME') ?: '');
        $directories = [...explode(':', (string) getenv('PATH')), ...array_filter([$home ? "{$home}/.local/bin" : null, '/opt/homebrew/bin', '/usr/local/bin'])];

        foreach ($directories as $directory) {
            if ($directory !== '' && is_file("{$directory}/{$name}") && is_executable("{$directory}/{$name}")) {
                return "{$directory}/{$name}";
            }
        }

        return $name;
    }

    final public function run(Agent $agent, string $input): string
    {
        return $this->execute($agent, $input, null, [], persist: false)['text'];
    }

    final public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
    {
        $conversation = Conversation::query()->findOrFail($conversationId);

        $result = $this->execute($agent, $message, $this->savedSession($conversation), array_map(ImageUploads::absolute(...), $images), persist: true);
        $this->store($conversation, $agent, $user, $message, $images, $result);

        return $result['text'];
    }

    /**
     * The session id is stored as "runtime:id", so a conversation that moved from one CLI to the other (or from the SDK)
     * starts a fresh session instead of handing one vendor's id to another.
     */
    private function savedSession(Conversation $conversation): ?string
    {
        $saved = (string) $conversation->external_session_id;

        return str_starts_with($saved, $this->name().':') ? substr($saved, strlen($this->name()) + 1) : null;
    }

    /**
     * @param  list<string>  $images  absolute paths
     * @return array{text: string, session: ?string, usage: array<string, int>}
     */
    private function execute(Agent $agent, string $message, ?string $session, array $images, bool $persist): array
    {
        $workspace = Workspace::for($agent->factoryInstance->project);
        $directory = $workspace->exists() ? $workspace->root : $this->emptyDirectory();

        try {
            $process = Process::path($directory)->env($this->environment())->timeout((int) config("lsf.{$this->configKey()}.timeout_seconds"))
                ->input($this->prompt($agent, $message, $session, $images))->run($this->command($agent, $session, $images, $persist));
        } catch (ProcessTimedOutException) {
            throw new RuntimeException($this->name().' took too long and was stopped.');
        }

        return $this->parse($process->output(), $process->successful(), $process->errorOutput());
    }

    /** The CLIs may start other programs (node, git), so they get the same extra directories on PATH. */
    final protected function environment(): array
    {
        $home = (string) (getenv('HOME') ?: '');
        $extra = array_filter([$home ? "{$home}/.local/bin" : null, '/opt/homebrew/bin', '/usr/local/bin']);

        return ['PATH' => implode(':', array_unique([...explode(':', (string) getenv('PATH')), ...$extra]))];
    }

    private function emptyDirectory(): string
    {
        $path = storage_path('app/lsf/cli-empty');
        File::ensureDirectoryExists($path);

        return $path;
    }

    /**
     * The messages are written after the CLI answered, in one step, so a failed turn leaves nothing behind. Ordered ids keep
     * the question before the answer when both land in the same second.
     *
     * @param  list<string>  $images  paths on the private disk
     * @param  array{text: string, session: ?string, usage: array<string, int>}  $result
     */
    private function store(Conversation $conversation, Agent $agent, User $user, string $message, array $images, array $result): void
    {
        DB::transaction(function () use ($conversation, $agent, $user, $message, $images, $result): void {
            $base = ['conversation_id' => $conversation->id, 'agent' => $agent->name, 'steps' => [], 'meta' => [], 'status' => 'completed'];

            ConversationMessage::query()->create($base + [
                'id' => (string) Str::orderedUuid(), 'role' => 'user', 'content' => $message, 'usage' => [],
                'participant_type' => User::class, 'participant_id' => $user->id,
                'attachments' => array_map(fn (string $path) => ['type' => 'local-image', 'path' => $path], $images),
            ]);
            ConversationMessage::query()->create($base + [
                'id' => (string) Str::orderedUuid(), 'role' => 'assistant', 'content' => $result['text'], 'usage' => $result['usage'], 'attachments' => [],
            ]);

            $result['session'] && $conversation->update(['external_session_id' => $this->name().':'.$result['session']]);
        });
    }
}
