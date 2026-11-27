<?php

namespace App\Services\AgentRuntimes;

use App\Models\Agent;
use App\Models\StepRun;
use App\Models\ToolCall;
use App\Services\AgentToolServer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Claude Code CLI in print mode, signed in as the server user (`claude auth login`). Anthropic limits what a
 * subscription login may be used for, so check its current terms before relying on this with a subscription.
 * An API key in ANTHROPIC_API_KEY makes the CLI bill the API instead.
 */
final class ClaudeCliRuntime extends CliRuntime
{
    /** The only tools Claude gets. Nothing can write, run a command or reach the network. */
    private const TOOLS = 'Read,Grep,Glob';

    public function name(): string
    {
        return 'claude-cli';
    }

    public function available(): bool
    {
        try {
            return Process::env($this->environment())->timeout(15)->run([$this->binary(), 'auth', 'status'])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function signInCommand(): string
    {
        return $this->cliName().' auth login';
    }

    /** Claude has no list command. These aliases always mean the latest model of that size, so the list does not go out of date. */
    public function models(): array
    {
        return array_values(collect((array) config('factory.claude.models'))->map(fn ($label, $id) => ['id' => (string) $id, 'label' => (string) $label])->all());
    }

    protected function configKey(): string
    {
        return 'claude';
    }

    /**
     * Claude can open pictures with its Read tool, so they are named in the message.
     *
     * @param  list<string>  $images  absolute paths
     */
    protected function prompt(Agent $agent, string $message, ?string $session, array $images): string
    {
        return $images ? $message."\n\nAttached pictures (open them with Read):\n".implode("\n", $images) : $message;
    }

    /** The Claude CLI can be started with a tool server, so its agents get the factory tools switched on for them. */
    protected function toolsFor(Agent $agent, ?StepRun $step = null): array
    {
        return AgentToolServer::toolsFor($agent, $step);
    }

    /** @var list<string> */
    private array $configFiles = [];

    /**
     * Where the CLI finds the tool server. It is a file only this user can read, because it holds the turn's token, and
     * a command line is visible to everyone on the machine.
     */
    private function toolServerConfig(string $token): string
    {
        $path = storage_path('app/factory/cli-tools/'.bin2hex(random_bytes(12)).'.json');
        File::ensureDirectoryExists(dirname($path), 0700);
        file_put_contents($path, (string) json_encode(['mcpServers' => [AgentToolServer::SERVER => [
            'type' => 'stdio', 'command' => PHP_BINARY, 'args' => [base_path('artisan'), 'factory:mcp'], 'env' => ['FACTORY_AGENT_TOOLS_TOKEN' => $token],
        ]]]));
        chmod($path, 0600);

        return $this->configFiles[] = $path;
    }

    protected function afterTurn(): void
    {
        foreach ($this->configFiles as $path) {
            @unlink($path);
        }
        $this->configFiles = [];
    }

    protected function command(Agent $agent, ?string $session, array $images, bool $persist): array
    {
        // Only the three read tools, no MCP servers, no user or project settings (so no hooks), and nothing that asks for permission.
        // Events stream as they happen, so the CLI's own reads go on the record before the agent messages the team.
        $command = [$this->binary(), '-p', '--output-format', 'stream-json', '--verbose', '--tools', self::TOOLS, '--permission-mode', 'dontAsk', '--strict-mcp-config', '--setting-sources', ''];
        // The factory tools the agent has been given, served for this turn by a tool server the CLI starts itself.
        if ($this->toolToken) {
            array_push($command, '--mcp-config', $this->toolServerConfig($this->toolToken), '--allowedTools', 'mcp__'.AgentToolServer::SERVER);
        }
        $persist || $command[] = '--no-session-persistence';
        $session && array_push($command, '--resume', $session);
        $agent->model && array_push($command, '--model', $agent->model);
        // Instructions are passed on every turn, but a resumed session keeps the ones it started with. Anything that must be current goes in the message.
        array_push($command, '--append-system-prompt', $this->instructions($agent));
        foreach (array_unique(array_map('dirname', $images)) as $directory) {
            array_push($command, '--add-dir', $directory);
        }

        return $command;
    }

    protected function parse(string $output, bool $ok, string $stderr): array
    {
        $result = collect(self::events($output))->firstWhere('type', 'result');

        if (! $ok || ! is_array($result) || ($result['is_error'] ?? false) || ! isset($result['result'])) {
            throw new RuntimeException('Claude could not answer: '.Str::limit((string) ($result['result'] ?? '') ?: trim($stderr) ?: 'no reply', 300));
        }

        $usage = array_map(intval(...), array_filter((array) ($result['usage'] ?? []), is_numeric(...)));

        return ['text' => (string) $result['result'], 'session' => $result['session_id'] ?? null, 'usage' => $usage];
    }

    /**
     * What the CLI printed, as events: one JSON object a line when it streams, or one JSON list (or, in older versions,
     * only the result object) when it does not.
     *
     * @return list<array<string, mixed>>
     */
    private static function events(string $output): array
    {
        $whole = json_decode($output, true);
        if (is_array($whole)) {
            return array_is_list($whole) ? array_values(array_filter($whole, 'is_array')) : [$whole];
        }

        return array_values(array_filter(array_map(fn (string $line): mixed => json_decode($line, true), explode("\n", $output)), 'is_array'));
    }

    /** The CLI's own read tools, and the name each goes on the record under (ToolCall::CLI_READS). */
    private const RECORDED = ['Read' => 'cli_read', 'Grep' => 'cli_grep', 'Glob' => 'cli_glob'];

    private string $pending = '';

    /** @var array<string, array{name: string, input: array<string, mixed>}> tool calls the CLI started, by id */
    private array $started = [];

    /** @var array<string, true> */
    private array $recorded = [];

    protected function beforeOutput(): void
    {
        $this->pending = '';
        $this->started = $this->recorded = [];
    }

    protected function onOutput(string $chunk): void
    {
        $this->pending .= $chunk;
        while (($end = strpos($this->pending, "\n")) !== false) {
            $line = substr($this->pending, 0, $end);
            $this->pending = substr($this->pending, $end + 1);
            is_array($event = json_decode($line, true)) && $this->see($event);
        }
    }

    protected function afterOutput(string $output): void
    {
        foreach (self::events($output) as $event) {
            $this->see($event);
        }
        $this->beforeOutput();
    }

    /**
     * A read the CLI started is remembered, and goes on the record once its result comes back, failed or not. Each once,
     * whether it was seen as it streamed or only in the whole output afterwards.
     *
     * @param  array<string, mixed>  $event
     */
    private function see(array $event): void
    {
        foreach ((array) data_get($event, 'message.content', []) as $part) {
            if (! is_array($part)) {
                continue;
            }
            $id = (string) ($part['id'] ?? $part['tool_use_id'] ?? '');
            if (($event['type'] ?? '') === 'assistant' && ($part['type'] ?? '') === 'tool_use' && isset(self::RECORDED[$part['name'] ?? ''])) {
                $this->started[$id] = ['name' => (string) $part['name'], 'input' => (array) ($part['input'] ?? [])];
            } elseif (($event['type'] ?? '') === 'user' && ($part['type'] ?? '') === 'tool_result' && isset($this->started[$id]) && ! isset($this->recorded[$id])) {
                $this->recorded[$id] = true;
                $this->record($this->started[$id]['name'], $this->started[$id]['input'], (bool) ($part['is_error'] ?? false));
            }
        }
    }

    /** @param  array<string, mixed>  $input */
    private function record(string $name, array $input, bool $failed): void
    {
        if ($this->turn === null) {
            return;
        }
        $path = fn (mixed $p): ?string => is_string($p) && $p !== '' ? $this->relative($p) : null;
        $kept = array_filter(match ($name) {
            'Read' => ['path' => $path($input['file_path'] ?? null), 'start_line' => $input['offset'] ?? null, 'limit' => $input['limit'] ?? null],
            default => ['pattern' => is_string($input['pattern'] ?? null) ? Str::limit($input['pattern'], 200) : null, 'path' => $path($input['path'] ?? null)],
        }, fn (mixed $v): bool => $v !== null);

        ToolCall::query()->create([
            'factory_id' => $this->turn['agent']->factory_id, 'agent_id' => $this->turn['agent']->id, 'step_run_id' => $this->turn['step']?->id,
            'conversation_id' => $this->turn['conversation']?->id, 'user_id' => $this->turn['user']?->id,
            'tool' => self::RECORDED[$name], 'status' => $failed ? 'failed' : 'completed', 'input' => $kept, 'duration_ms' => 0,
            'error' => $failed ? 'The CLI could not do this.' : null,
        ]);
    }

    /** A path inside the folder the CLI works in, relative to it; anything else only by its name. */
    private function relative(string $path): string
    {
        $root = rtrim((string) (realpath($this->turn['directory'] ?? '') ?: ($this->turn['directory'] ?? '')), '/');
        $full = realpath($path) ?: $path;

        return $root !== '' && str_starts_with($full, $root.'/') ? substr($full, strlen($root) + 1) : 'outside the project: '.basename($path);
    }
}
