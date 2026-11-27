<?php

namespace App\Services\AgentRuntimes;

use App\Contracts\AgentRuntime;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\StepRun;
use App\Models\User;
use App\Operations\Collections;
use App\Pipeline\PipelineTools;
use App\Services\AgentToolServer;
use App\Services\Compaction;
use App\Services\ImageUploads;
use App\Tools\CollectionTool;
use App\Tools\FactoryTool;
use App\Workspaces\WorkingCopy;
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
 * factory cannot check. So each subclass must start it read-only, and it runs inside the factory's working copy or the
 * project's read-only snapshot (or an empty folder when the agent has no project) and never gets the factory's tools.
 * Nothing here builds a command from model output: arguments are fixed, and the prompt goes in on stdin.
 */
abstract class CliRuntime implements AgentRuntime
{
    /** The factory tools that work in a working copy. An agent with any of them starts its turn in that copy. */
    private const COPY_TOOLS = ['write_file', 'edit_file', 'show_diff', 'run_check', 'bash'];

    /** Told to every CLI agent. Without it a model tries to reach the factory from its sandbox and invents commands when that fails. */
    private const NOTE = 'You run as a read-only command line agent inside a software factory. You have no factory tools, no network and no way to change your own settings, so do not try to reach the factory server or run its commands. If someone asks you to switch your model or runtime, tell them to use the model dropdown under the message box, or Settings, Model.';

    /** Told to a CLI agent that was given factory tools for this turn. */
    private const NOTE_WITH_TOOLS = 'You run as a command line agent inside a software factory. Your own file tools only read, and they read the copy of the project your factory tools change, in the folder you start in. To act on the factory, call your factory tools: they come from the "factory" tool server and their names start with mcp__factory__. They are the only way to reach the factory, so do not try to run its commands or reach its server any other way. When a tool says a person must approve, tell the person and wait.';

    /** The agent's own instructions, then what it is and is not able to do here. */
    final protected function instructions(Agent $agent): string
    {
        $tools = $this->toolsFor($agent, $this->step);
        // A pipeline step is told only its own prompt: its task, with its duty's tools, is in the message. Team and
        // conversation rules are about tools it does not have there.
        if (PipelineTools::duty($this->step) !== null) {
            return trim(trim((string) $agent->instructions)."\n\n".($tools === [] ? self::NOTE : self::NOTE_WITH_TOOLS));
        }

        // A member is told its lane. The lead's team rules are about tools a CLI agent does not have, so it gets none here: it is told who is on the team with each message (see withTeam).
        $team = $agent->exists && ! $agent->isLead() ? "\n\n".$agent->teamRules() : '';

        // A lead with its team tools is told how to run the team, as on the factory agent.
        if ($agent->exists && $agent->isLead() && isset($tools['update_team_member'])) {
            $team = "\n\n".$agent->teamRules();
        }

        // The rules for the team's shared conversations, for an agent that can post in them.
        $agent->exists && isset($tools['team_send']) && ($rules = $agent->conversationRules()) !== '' && $team .= "\n\n".$rules;
        // How to write a spec, for an agent that can draft one.
        $agent->exists && isset($tools['draft_spec']) && ($rules = $agent->specRules()) !== '' && $team .= "\n\n".$rules;

        return trim(trim((string) $agent->instructions).$team."\n\n".($tools === [] ? self::NOTE : self::NOTE_WITH_TOOLS));
    }

    /**
     * A lead's message with the team as it is now put in front of it. It goes with every message and not in the
     * instructions, because a CLI session that is resumed keeps the instructions it started with: a team that changed,
     * or a conversation begun before the lead was told about its team, would never see the list otherwise.
     * Only what is sent to the CLI carries it. The stored message is what the person wrote.
     */
    final protected function withTeam(Agent $agent, string $message): string
    {
        $tools = $this->toolsFor($agent, $this->step);
        // A pipeline step's message is complete as it is.
        if (PipelineTools::duty($this->step) !== null) {
            return $tools === [] ? $message : 'You have factory tools in this step: '.implode(', ', array_keys($tools)).". Their names start with mcp__factory__.\n\n".$message;
        }
        $notes = [];
        // A conversation that began before the agent had tools was told it has none, and still believes it.
        $tools !== [] && $notes[] = 'You have factory tools in this turn, whatever you were told earlier: '.implode(', ', array_keys($tools)).'. Their names start with mcp__factory__.';
        // A lead with nobody on its team has nothing to be told.
        if ($agent->exists && $agent->isLead() && Agent::query()->where('factory_id', $agent->factory_id)->whereKeyNot($agent->id)->exists()) {
            $notes[] = $agent->teamFacts(isset($tools['update_team_member']));
        }
        // How worktrees work, for an agent with the Worktrees harness. Here, so a session resumed from before it had the
        // harness is told too.
        if ($agent->exists && isset($tools['list_worktrees']) && ($rules = $agent->worktreeRules()) !== '') {
            $notes[] = $rules;
        }
        // The factory's collections, for an agent that has any of their tools. Here, not in the instructions, because a
        // resumed CLI session keeps the instructions it started with.
        if ($agent->exists && array_filter($tools, fn (FactoryTool $t): bool => $t instanceof CollectionTool)) {
            $notes[] = Collections::promptNote($agent->factory_id);
        }

        return $notes === [] ? $message : "[Note from the factory, not from the person. It is correct even where it differs from what you said earlier.\n".implode("\n", $notes)."]\n\n{$message}";
    }

    /**
     * The factory tools this runtime can hand the agent for a turn. None unless the CLI can be started with a tool
     * server, which each subclass says for itself.
     *
     * @return array<string, FactoryTool>
     */
    protected function toolsFor(Agent $agent, ?StepRun $step = null): array
    {
        return [];
    }

    /** The workflow step the turn in progress belongs to, if any. */
    protected ?StepRun $step = null;

    /** The token of the grant for the turn in progress, for a subclass that starts its CLI with the tool server. */
    protected ?string $toolToken = null;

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
        $result = $this->execute($agent, $input, null, [], persist: false, step: $step);
        // What the step cost, kept on it so a run can be held to its budget.
        $step && $step->update(['input' => [...(array) $step->input, 'usage' => $result['usage']]]);

        return $result['text'];
    }

    final public function reply(Agent $agent, string $conversationId, User $user, string $message, array $images = []): string
    {
        $conversation = Conversation::query()->findOrFail($conversationId);
        $session = $this->savedSession($conversation);
        // A fresh session for a compacted conversation is told what came before; the stored message stays the person's own.
        $carry = $session === null ? Compaction::carryOver($conversation) : '';

        $result = $this->execute($agent, $carry === '' ? $message : "{$carry}\n\n{$message}", $session, array_map(ImageUploads::absolute(...), $images), persist: true, conversation: $conversation, user: $user);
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
    private function execute(Agent $agent, string $message, ?string $session, array $images, bool $persist, ?Conversation $conversation = null, ?User $user = null, ?StepRun $step = null): array
    {
        $directory = $this->directory($agent, $step);

        $this->step = $step;
        $seconds = (int) config("factory.{$this->configKey()}.timeout_seconds");
        // The agent's factory tools are open for this turn only, and closed again however it ends.
        $this->toolToken = $this->toolsFor($agent, $step) === [] ? null : AgentToolServer::grant($agent, $conversation, $user, $step, $seconds + 60);

        $this->turn = ['agent' => $agent, 'conversation' => $conversation, 'user' => $user, 'step' => $step, 'directory' => $directory];
        $this->beforeOutput();

        try {
            $turn = fn (?string $session) => Process::path($directory)->env($this->environment())->timeout($seconds)
                ->input($this->prompt($agent, $this->withTeam($agent, $message), $session, $images))
                ->run($this->command($agent, $session, $images, $persist), function (string $type, string $chunk): void {
                    $type === 'out' && $this->onOutput($chunk);
                });
            $process = $turn($session);
            // A CLI keeps its sessions by the folder it started in. A conversation whose folder changed (its factory's copy
            // was made since its last turn) starts a fresh session instead of failing on every turn.
            if ($session !== null && ! $process->successful() && str_contains($process->output().$process->errorOutput(), 'No conversation found')) {
                $process = $turn(null);
            }
        } catch (ProcessTimedOutException) {
            throw new RuntimeException($this->name().' took too long and was stopped.');
        } finally {
            $this->toolToken && AgentToolServer::revoke($this->toolToken);
            $this->toolToken = null;
            $this->step = null;
            $this->afterTurn();
        }

        try {
            $this->afterOutput($process->output());
        } finally {
            $this->turn = null;
        }

        return $this->parse($process->output(), $process->successful(), $process->errorOutput());
    }

    /**
     * Where the CLI starts: the copy the agent's coding tools change (the run's in a run, its own with the Worktrees
     * harness, otherwise the factory's), once
     * there is one, so the CLI's own Read, Glob and Grep see what those tools wrote. An agent that can change code gets its
     * copy made before the turn, so a file it writes in this turn can be read in this turn. Otherwise the project's
     * snapshot, or an empty folder when the project has none.
     */
    private function directory(Agent $agent, ?StepRun $step): string
    {
        $factory = $agent->factoryInstance;
        $copy = WorkingCopy::forContext($factory, $step, $agent);
        if (! $copy->exists() && Workspace::for($factory->project)->exists() && array_intersect_key($this->toolsFor($agent, $step), array_flip(self::COPY_TOOLS)) !== []) {
            $copy->prepare();
        }
        $workspace = WorkingCopy::reader($factory, $step, $agent);

        return $workspace->exists() ? $workspace->root : $this->emptyDirectory();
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

    /** Clean up anything a subclass made for the turn. */
    protected function afterTurn(): void {}

    /**
     * Who and where the turn in progress is for, so a subclass can put what the CLI does on the record as it happens.
     *
     * @var array{agent: Agent, conversation: ?Conversation, user: ?User, step: ?StepRun, directory: string}|null
     */
    protected ?array $turn = null;

    /** A new turn starts: nothing a turn before left half done carries over. */
    protected function beforeOutput(): void {}

    /** A piece of what the CLI printed, as it prints it. */
    protected function onOutput(string $chunk): void {}

    /** Everything the CLI printed, once it has finished, for whatever the pieces missed. */
    protected function afterOutput(string $output): void {}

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
