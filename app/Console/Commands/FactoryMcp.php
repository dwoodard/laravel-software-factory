<?php

namespace App\Console\Commands;

use App\Services\AgentToolServer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('factory:mcp')]
#[Description('The tool server a CLI agent is started with for one turn. It reads its grant from FACTORY_AGENT_TOOLS_TOKEN and is not meant to be run by hand')]
class FactoryMcp extends Command
{
    /** One JSON message per line in, one per line out. Nothing else is ever written to stdout, or the CLI could not read it. */
    public function handle(AgentToolServer $server): int
    {
        $token = (string) getenv('FACTORY_AGENT_TOOLS_TOKEN');
        $in = fopen('php://stdin', 'r');
        $out = fopen('php://stdout', 'w');
        if (! $in || ! $out) {
            return self::FAILURE;
        }

        while (($line = fgets($in)) !== false) {
            $message = json_decode(trim($line), true);
            if (! is_array($message)) {
                continue;
            }

            try {
                $answer = $server->handle($token, $message);
            } catch (Throwable $e) {
                $answer = isset($message['id']) ? ['jsonrpc' => '2.0', 'id' => $message['id'], 'error' => ['code' => -32603, 'message' => $e->getMessage()]] : null;
            }

            if ($answer !== null) {
                fwrite($out, json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
                fflush($out);
            }
        }

        return self::SUCCESS;
    }
}
