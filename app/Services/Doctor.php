<?php

namespace App\Services;

use App\Services\AgentRuntimes\AgentRuntimeRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * Whether this machine can run the factory: the services it needs are up, the scheduler is firing, and every runtime
 * an agent uses can answer. A failure stops `just doctor`. A warning (a hosted model with no price) does not.
 */
final class Doctor
{
    /** Written by factory:cron each time it runs. The scheduler runs it every minute. */
    public const HEARTBEAT_KEY = 'factory:cron:heartbeat';

    public const MIN_PHP = '8.3.0';

    /** @var list<string> */
    public const EXTENSIONS = ['pdo_mysql', 'redis', 'pcntl', 'posix', 'mbstring', 'curl', 'openssl'];

    public function __construct(private AgentRuntimeRegistry $runtimes, private ModelCatalog $catalog) {}

    public static function beat(): void
    {
        Cache::forever(self::HEARTBEAT_KEY, now()->getTimestamp());
    }

    /** @return list<array{check: string, status: 'ok'|'fail'|'warn', detail: string}> */
    public function run(): array
    {
        return [
            $this->php(),
            $this->extensions(),
            $this->attempt('MySQL', fn () => DB::select('select 1') ? 'connected to '.DB::getDatabaseName() : 'no answer'),
            $this->attempt('Redis', fn () => Redis::connection()->ping() ? 'answered ping' : 'no answer'),
            $this->horizon(),
            $this->scheduler(),
            $this->reverb(),
            ...$this->agentRuntimes(),
            ...$this->prices(),
        ];
    }

    /** @return array{check: string, status: 'ok'|'fail'|'warn', detail: string} */
    public function php(): array
    {
        return self::result('PHP', version_compare(PHP_VERSION, self::MIN_PHP, '>='), PHP_VERSION.' (needs '.self::MIN_PHP.' or later)');
    }

    /** @return array{check: string, status: 'ok'|'fail'|'warn', detail: string} */
    public function extensions(): array
    {
        $missing = array_values(array_filter(self::EXTENSIONS, fn (string $e) => ! extension_loaded($e)));

        return self::result('PHP extensions', $missing === [], $missing === [] ? implode(', ', self::EXTENSIONS) : 'missing: '.implode(', ', $missing));
    }

    /** @return array{check: string, status: 'ok'|'fail'|'warn', detail: string} */
    public function horizon(): array
    {
        return $this->attempt('Horizon', function () {
            $masters = app(MasterSupervisorRepository::class)->all();

            if ($masters === []) {
                throw new \RuntimeException('not running: start it with just dev or just horizon');
            }

            return collect($masters)->every(fn ($m) => $m->status === 'paused') ? throw new \RuntimeException('paused') : 'running';
        });
    }

    /** @return array{check: string, status: 'ok'|'fail'|'warn', detail: string} */
    public function scheduler(): array
    {
        // Redis keeps a number as a plain string, so it comes back as one.
        $beat = Cache::get(self::HEARTBEAT_KEY);

        if (! is_numeric($beat)) {
            return self::result('Scheduler', false, 'factory:cron has never run: start it with just dev or just schedule');
        }

        $age = now()->getTimestamp() - (int) $beat;

        return self::result('Scheduler', $age <= 120, "factory:cron last ran {$age}s ago".($age > 120 ? ': start it with just dev or just schedule' : ''));
    }

    /** @return array{check: string, status: 'ok'|'fail'|'warn', detail: string} */
    public function reverb(): array
    {
        $port = (int) config('reverb.servers.reverb.port');
        $socket = @fsockopen('127.0.0.1', $port, $code, $message, 2);

        if ($socket) {
            fclose($socket);
        }

        return self::result('Reverb', (bool) $socket, $socket ? "listening on {$port}" : "nothing listening on {$port}");
    }

    /**
     * The runtime every agent uses, and the default for new agents.
     *
     * @return list<array{check: string, status: 'ok'|'fail'|'warn', detail: string}>
     */
    public function agentRuntimes(): array
    {
        $names = DB::table('factory_agents')->distinct()->pluck('runtime')->push(config('factory.agent_runtime'))->filter()->unique()->sort()->values();

        return array_values(array_map(fn (string $name) => $this->attempt("Runtime {$name}", fn () => $this->runtimes->for($name)->available()
            ? 'available'
            : throw new \RuntimeException('not available: check its sign-in or provider settings')), $names->all()));
    }

    /**
     * A hosted model with no price is reported in tokens, not dollars, so its cost cannot be limited.
     *
     * @return list<array{check: string, status: 'ok'|'fail'|'warn', detail: string}>
     */
    public function prices(): array
    {
        $unpriced = DB::table('factory_agents')->distinct()->get(['runtime', 'provider', 'model'])
            ->map(function (object $agent) {
                $provider = (string) ($agent->runtime === 'laravel-ai' ? ($agent->provider ?: config('factory.default_provider')) : $agent->runtime);
                $model = (string) ($agent->model ?: config('factory.default_model'));

                return Cost::price($this->catalog, $provider, $model) === null ? "{$provider}/{$model}" : null;
            })->filter()->unique()->sort()->values();

        return $unpriced->isEmpty()
            ? [['check' => 'Prices', 'status' => 'ok', 'detail' => 'every model an agent uses has a price']]
            : [['check' => 'Prices', 'status' => 'warn', 'detail' => 'no price in factory.prices for '.$unpriced->implode(', ')]];
    }

    /** @return array{check: string, status: 'ok'|'fail'|'warn', detail: string} */
    private function attempt(string $check, callable $probe): array
    {
        try {
            return self::result($check, true, (string) $probe());
        } catch (Throwable $e) {
            return self::result($check, false, $e->getMessage());
        }
    }

    /** @return array{check: string, status: 'ok'|'fail'|'warn', detail: string} */
    private static function result(string $check, bool $ok, string $detail): array
    {
        return ['check' => $check, 'status' => $ok ? 'ok' : 'fail', 'detail' => $detail];
    }
}
