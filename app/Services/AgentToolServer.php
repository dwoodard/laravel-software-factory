<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\StepRun;
use App\Models\User;
use App\Pipeline\PipelineTools;
use App\Tools\FactoryTool;
use App\Tools\ToolContext;
use App\Tools\ToolExecutor;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Gives an agent that runs on a CLI the factory tools it has been given, for one turn. The CLI starts a small tool
 * server (the `factory:mcp` command) and talks to it over stdin and stdout in the Model Context Protocol.
 *
 * It grants nothing new. A grant names an agent and its turn, and every call goes through the same executor as any
 * other agent's: only tools that are approved and switched on for that agent run, and approvals are asked for as usual.
 * The grant is a random token that lasts one turn. What the model sends decides which tool and arguments, never whose.
 */
final class AgentToolServer
{
    public const SERVER = 'factory';

    /** A CLI has its own tools for reading files, so the factory's are left out to keep its list short. */
    private const OWN = ['list_files', 'read_file', 'search_files'];

    public function __construct(private ToolExecutor $executor) {}

    /**
     * The factory tools this agent may call from a CLI: approved, switched on for it, and not a file reader.
     *
     * @return array<string, FactoryTool> keyed by name
     */
    public static function toolsFor(Agent $agent, ?StepRun $step = null): array
    {
        if (! $agent->exists) {
            return [];
        }
        $names = $agent->tools()->wherePivot('enabled', true)->where('approved', true)->whereNotIn('name', self::OWN)->pluck('name');

        // A pipeline step is only offered its duty's tools.
        return PipelineTools::narrow(array_intersect_key(ToolRegistry::forFactory($agent->factoryInstance), $names->flip()->all()), $step);
    }

    /** Open a grant for one turn. The token is what the tool server is started with. */
    public static function grant(Agent $agent, ?Conversation $conversation, ?User $user, ?StepRun $step, int $seconds): string
    {
        $token = Str::random(48);
        Cache::put(self::key($token), ['agent' => $agent->id, 'conversation' => $conversation?->id, 'user' => $user?->id, 'step' => $step?->id], max(60, $seconds));

        return $token;
    }

    public static function revoke(string $token): void
    {
        Cache::forget(self::key($token));
    }

    /** Who a token speaks for, read again on every request so a revoked or expired grant stops at once. */
    public static function context(string $token): ?ToolContext
    {
        $grant = $token === '' ? null : Cache::get(self::key($token));
        $agent = is_array($grant) ? Agent::query()->whereKey((int) $grant['agent'])->first() : null;
        if (! $agent) {
            return null;
        }

        return new ToolContext(
            $agent->factoryInstance, $agent,
            $grant['conversation'] ? Conversation::query()->where('factory_id', $agent->factory_id)->whereKey((string) $grant['conversation'])->first() : null,
            $grant['user'] ? User::query()->whereKey((int) $grant['user'])->first() : null,
            null,
            $grant['step'] ? StepRun::query()->whereKey((int) $grant['step'])->first() : null,
        );
    }

    /**
     * Answer one protocol message. Returns null for a notification, which gets no answer.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    public function handle(string $token, array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = (string) ($message['method'] ?? '');
        if ($id === null) {
            return null;
        }

        $context = self::context($token);
        $reply = fn (array $result) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        $fail = fn (int $code, string $text) => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $text]];

        if ($method === 'initialize') {
            return $reply([
                'protocolVersion' => (string) data_get($message, 'params.protocolVersion', '2025-06-18'),
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => 'software-factory', 'version' => '1.0.0'],
            ]);
        }
        if ($method === 'ping') {
            return $reply([]);
        }
        if (! $context) {
            return $fail(-32001, 'This turn is over, so its factory tools are closed.');
        }

        $tools = self::toolsFor($context->agent, $context->stepRun);

        if ($method === 'tools/list') {
            return $reply(['tools' => array_values(array_map(fn (FactoryTool $tool) => [
                'name' => ToolRegistry::nameOf($tool), 'description' => $tool->description(), 'inputSchema' => ToolRegistry::inputSchema($tool),
            ], $tools))]);
        }

        if ($method === 'tools/call') {
            $name = (string) data_get($message, 'params.name');
            $tool = $tools[$name] ?? null;
            if (! $tool) {
                return $reply(['content' => [['type' => 'text', 'text' => "The tool \"{$name}\" is not switched on for you. A person can switch it on in Settings, Tools."]], 'isError' => true]);
            }

            // The executor checks again, records the call and asks for approvals, exactly as for any other agent.
            $result = $this->executor->execute($tool, $context, (array) data_get($message, 'params.arguments', []));

            return $reply(['content' => [['type' => 'text', 'text' => (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]], 'isError' => array_key_exists('error', $result)]);
        }

        return $fail(-32601, "Method not found: {$method}");
    }

    private static function key(string $token): string
    {
        return 'factory:agent-tools:'.hash('sha256', $token);
    }
}
