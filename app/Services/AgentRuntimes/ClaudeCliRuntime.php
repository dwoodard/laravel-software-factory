<?php

namespace App\Services\AgentRuntimes;

use App\Models\Agent;
use App\Models\StepRun;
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
        $command = [$this->binary(), '-p', '--output-format', 'json', '--tools', self::TOOLS, '--permission-mode', 'dontAsk', '--strict-mcp-config', '--setting-sources', ''];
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
        $events = json_decode($output, true);
        // Print mode returns a list of events (or, in older versions, only the result object).
        $result = is_array($events) ? (array_is_list($events) ? collect($events)->firstWhere('type', 'result') : $events) : null;

        if (! $ok || ! is_array($result) || ($result['is_error'] ?? false) || ! isset($result['result'])) {
            throw new RuntimeException('Claude could not answer: '.Str::limit((string) ($result['result'] ?? '') ?: trim($stderr) ?: 'no reply', 300));
        }

        $usage = array_map(intval(...), array_filter((array) ($result['usage'] ?? []), is_numeric(...)));

        return ['text' => (string) $result['result'], 'session' => $result['session_id'] ?? null, 'usage' => $usage];
    }
}
