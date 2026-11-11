<?php

namespace App\Services\AgentRuntimes;

use App\Models\Agent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/** Codex CLI, signed in with the server user's ChatGPT account (`codex login`). */
final class CodexCliRuntime extends CliRuntime
{
    public function name(): string
    {
        return 'codex-cli';
    }

    public function available(): bool
    {
        try {
            return Process::env($this->environment())->timeout(15)->run([$this->binary(), 'login', 'status'])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function signInCommand(): string
    {
        return $this->cliName().' login';
    }

    /**
     * Codex's own catalog (`codex debug models`), which already reflects the server user's Codex config. Models Codex marks
     * hidden are left out, and so are hosted ":cloud" ones, which are not this account's own and may cost money.
     */
    public function models(): array
    {
        return Cache::remember('lsf.codex-models', now()->addMinutes(10), function (): array {
            try {
                $process = Process::env($this->environment())->timeout(15)->run([$this->binary(), 'debug', 'models']);
                $catalog = $process->successful() ? json_decode($process->output(), true) : null;
            } catch (\Throwable) {
                return [];
            }

            return collect((array) ($catalog['models'] ?? []))
                ->filter(fn ($m) => is_array($m) && ($m['visibility'] ?? null) === 'list' && isset($m['slug']) && ! str_contains(strtolower($m['slug']), 'cloud'))
                ->sortBy(fn ($m) => $m['priority'] ?? 0)
                ->map(fn ($m) => ['id' => (string) $m['slug'], 'label' => (string) ($m['display_name'] ?? $m['slug'])])
                ->values()->all();
        });
    }

    protected function configKey(): string
    {
        return 'codex';
    }

    /** Codex has no system prompt slot here, so the agent's instructions lead the first message of a conversation. */
    protected function prompt(Agent $agent, string $message, ?string $session, array $images): string
    {
        $instructions = trim((string) $agent->instructions);

        return $session || $instructions === '' ? $message : "{$instructions}\n\n---\n\n{$message}";
    }

    protected function command(Agent $agent, ?string $session, array $images, bool $persist): array
    {
        $command = [$this->binary(), 'exec'];
        $session && $command[] = 'resume';
        // `resume` takes no --sandbox or --cd, so read-only is set as config and the folder is the process's own.
        array_push($command, '--json', '-c', 'sandbox_mode="read-only"', '--skip-git-repo-check');
        $persist || $command[] = '--ephemeral';
        $agent->model && array_push($command, '--model', $agent->model);
        foreach ($images as $image) {
            array_push($command, '--image', $image);
        }
        $session && $command[] = $session;
        $command[] = '-';

        return $command;
    }

    protected function parse(string $output, bool $ok, string $stderr): array
    {
        $text = null;
        $session = null;
        $usage = [];
        $error = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $event = json_decode($line, true);
            if (! is_array($event)) {
                continue;
            }
            match ($event['type'] ?? null) {
                'thread.started' => $session = $event['thread_id'] ?? $session,
                'item.completed' => ($event['item']['type'] ?? null) === 'agent_message' ? $text = (string) ($event['item']['text'] ?? '') : null,
                'turn.completed' => $usage = array_map(intval(...), array_filter((array) ($event['usage'] ?? []), is_numeric(...))),
                'turn.failed', 'error' => $error = (string) ($event['error']['message'] ?? $event['message'] ?? 'unknown error'),
                default => null,
            };
        }

        if (! $ok || $text === null) {
            throw new RuntimeException('Codex could not answer: '.Str::limit($error ?: trim($stderr) ?: 'no reply', 300));
        }

        return ['text' => $text, 'session' => $session, 'usage' => $usage];
    }
}
