<?php

namespace App\Services\ModelLoading;

use App\Contracts\ModelLoader;
use Closure;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * LM Studio loads a model silently on first use, and its HTTP API says only "loaded" or "not loaded". Its command line
 * shows a real percentage, but only when it thinks it is talking to a terminal, so it is run under a pseudo-terminal and
 * the percentages are read from what it prints. The command and its arguments are fixed. The model name is checked first.
 */
final class LmStudioLoader implements ModelLoader
{
    /** @param  Closure(list<string>, callable(string): void): int|null  $runner  runs a command, feeding output to the callback, returns the exit code */
    public function __construct(private readonly ?Closure $runner = null) {}

    public function handles(string $provider): bool
    {
        return config("ai.providers.{$provider}.catalog") === 'lmstudio';
    }

    public function isLoaded(string $provider, string $model): ?bool
    {
        try {
            $base = (string) preg_replace('#/v1/?$#', '', rtrim((string) config("ai.providers.{$provider}.url"), '/'));
            foreach ((array) (Http::timeout(3)->get("{$base}/api/v0/models")->json('data') ?? []) as $row) {
                if (is_array($row) && ($row['id'] ?? null) === $model) {
                    return ($row['state'] ?? null) === 'loaded';
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function load(string $provider, string $model, int $contextWindow, callable $report): void
    {
        $output = '';
        $highest = -1;
        $code = ($this->runner ?? $this->terminalRunner(...))([$this->cli(), 'load', $model, '-c', (string) max(1024, $contextWindow), '-y'], function (string $chunk) use (&$output, &$highest, $report): void {
            $output = substr($output.$chunk, -2000);
            $percent = self::percentIn($chunk);
            if ($percent !== null && $percent > $highest) {
                $highest = $percent;
                $report(new LoadProgress($percent));
            }
        });

        if ($code !== 0) {
            throw new RuntimeException('LM Studio could not load the model: '.trim((string) preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', $output)));
        }
    }

    /** The highest "N%" in a piece of terminal output, or null. */
    public static function percentIn(string $chunk): ?int
    {
        if (! preg_match_all('/(\d{1,3})\s*%/', $chunk, $matches)) {
            return null;
        }

        return min(100, max(array_map('intval', $matches[1])));
    }

    private function cli(): string
    {
        $configured = (string) config('factory.model_loading.lms');
        $found = str_contains($configured, '/') ? (is_executable($configured) ? $configured : null) : (new ExecutableFinder)->find($configured);
        $found ??= ($home = getenv('HOME')) && is_executable("{$home}/.lmstudio/bin/lms") ? "{$home}/.lmstudio/bin/lms" : null;

        return $found ?? throw new RuntimeException('The LM Studio command line (lms) was not found. Set LMSTUDIO_CLI to its path.');
    }

    /** @param  list<string>  $command */
    private function terminalRunner(array $command, callable $onOutput): int
    {
        $process = new Process($command);
        $process->setTimeout(900);
        if (Process::isPtySupported()) {
            $process->setPty(true);
        }

        return $process->run(fn (string $type, string $buffer) => $onOutput($buffer));
    }
}
