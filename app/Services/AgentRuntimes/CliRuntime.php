<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\StepRun;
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
    /** Told to every CLI agent. Without it a model tries to reach the factory from its sandbox and invents commands when that fails. */
    private const NOTE = 'You run as a read-only command line agent inside a software factory. You have no factory tools, no network and no way to change your own settings, so do not try to reach the factory server or run its commands. If someone asks you to switch your model or runtime, tell them to use the model dropdown under the message box, or Settings, Model.';

    /** The agent's own instructions, then what it is and is not able to do here. */
    final protected function instructions(Agent $agent): string
    {
        // A member is told its lane. The lead's team rules are about tools a CLI agent does not have, so it gets none here: it is told who is on the team with each message (see withTeam).
        $team = $agent->exists && ! $agent->isLead() ? "\n\n".$agent->teamRules() : '';

        return trim(trim((string) $agent->instructions).$team."\n\n".self::NOTE);
    }

    /**
     * A lead's message with the team as it is now put in front of it. It goes with every message and not in the
     * instructions, because a CLI session that is resumed keeps the instructions it started with: a team that changed,
     * or a conversation begun before the lead was told about its team, would never see the list otherwise.
     * Only what is sent to the CLI carries it. The stored message is what the person wrote.
     */
    final protected function withTeam(Agent $agent, string $message): string
    {
        // A lead with nobody on its team has nothing to be told.
        return $agent->exists && $agent->isLead() && Agent::query()->where('factory_id', $agent->factory_id)->whereKeyNot($agent->id)->exists()
            ? "[Note from the factory, not from the person. Use it to answer questions about your team. It is correct even where it differs from what you said earlier.\n{$agent->teamFacts()}]\n\n{$message}"
            : $message;
    }

    /** The command a person runs in a terminal, as the server user, to sign this CLI in. */
    abstract public function signInCommand(): string;

    /**
     * The models this CLI offers, for the model picker. An empty list means the CLI could not say, and the picker falls back to typing.
     *
     * @return list<array{id: string, label: string}>
     */
    abstract public function models(): array;

    /** The config key under `factory.` that holds this CLI's `binary` and `timeout_seconds`. */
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

    /**
     * The text sent on stdin.
     *
     * @param  list<string>  $images  absolute paths
     */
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
        return (string) config("factory.{$this->configKey()}.binary");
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

    final public function run(Agent $agent, string $input, ?StepRun $step = null): string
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
            $process = Process::path($directory)->env($this->environment())->timeout((int) config("factory.{$this->configKey()}.timeout_seconds"))
                ->input($this->prompt($agent, $this->withTeam($agent, $message), $session, $images))->run($this->command($agent, $session, $images, $persist));
        } catch (ProcessTimedOutException) {
            throw new RuntimeException($this->name().' took too long and was stopped.');
        }

        return $this->parse($process->output(), $process->successful(), $process->errorOutput());
    }

    /**
     * The CLIs may start other programs (node, git), so they get the same extra directories on PATH.
     *
     * @return array<string, string>
     */
    final protected function environment(): array
    {
        $home = (string) (getenv('HOME') ?: '');
        $extra = array_filter([$home ? "{$home}/.local/bin" : null, '/opt/homebrew/bin', '/usr/local/bin']);

        return ['PATH' => implode(':', array_unique([...explode(':', (string) getenv('PATH')), ...$extra]))];
    }

    private function emptyDirectory(): string
    {
        $path = storage_path('app/factory/cli-empty');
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
                'meta' => ['provider' => $this->name(), 'model' => $agent->model],
            ]);

            $result['session'] && $conversation->update(['external_session_id' => $this->name().':'.$result['session']]);
        });
    }
}
