# Setup

How to bring Laravel Software Factory up on a Mac, and the errors seen doing it. The `justfile` holds the commands.
This page holds what the justfile does not.

## What it needs

| Need                                                                                       | How it is provided here                                                                               | Checked by `just doctor`                  |
| ------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------- | ----------------------------------------- |
| PHP 8.3 or later (8.5 in use) with pdo_mysql, redis, pcntl, posix, mbstring, curl, openssl | Flock's PHP                                                                                           | yes                                       |
| MySQL on 3306                                                                              | Flock service                                                                                         | yes                                       |
| Redis on 6379 (queue, cache)                                                               | Flock service                                                                                         | yes                                       |
| Web server                                                                                 | Flock serves https://laravel-software-factory.test                                                    | no                                        |
| Horizon (queue workers)                                                                    | `just dev`                                                                                            | yes                                       |
| Scheduler (`factory:reconcile`, `factory:cron` every minute)                               | `just dev`                                                                                            | yes, by a heartbeat `factory:cron` writes |
| Reverb on 8081                                                                             | `just dev`                                                                                            | yes                                       |
| A model runtime                                                                            | `claude auth login` for claude-cli, `codex login` for codex-cli, or LM Studio / Ollama for laravel-ai | yes, for each runtime an agent uses       |

## First time

```bash
just install          # composer and npm dependencies
just env              # .env from .env.example, plus an app key. Leaves an existing .env alone
```

Then edit `.env`. `.env.example` uses SQLite; this machine uses MySQL:

```bash
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=laravel_software_factory
DB_USERNAME=root
DB_PASSWORD=
QUEUE_CONNECTION=redis
CACHE_STORE=redis
BROADCAST_CONNECTION=reverb
REVERB_PORT=8081
FACTORY_CONTEXT_WINDOW=32768
```

```bash
just fresh            # rebuilds the database and seeds admin@admin.com / asdfasdf. Destroys local data
just dev              # scheduler, Horizon, Reverb, Vite, log tail
just doctor           # every check should be ok
```

Sign the runtimes in as the user that runs Horizon, because the workers start the CLIs: `claude auth login`,
`codex login`.

## Every day

- `just dev` restarts Horizon whenever a file changes (`horizon:listen`). If Horizon runs some other way, run
  `php artisan horizon:terminate` after changing a tool, config or a constructor (L1).
- Stop other copies of Reverb or Horizon before `just dev`, or two sets of workers run.
- `just doctor` exits non-zero on any failure, so it can gate a script. A hosted model with no entry in
  `factory.prices` is a warning: its cost shows as tokens.

## Tests

- `just test` runs every check in order and stops at the first failure: Pint, Vue types, PHPStan, Pest on SQLite,
  Pest on MySQL as CI does, and the production build. In a terminal it shows the steps as a checklist that turns
  green, with a test count beside Pest. Under a failed step it prints at most 10 lines of `file:line what failed`.
  Run anywhere else (an agent, a pipe) it prints only `ok` or the failure. The full output of a failed step is in
  `storage/logs/test.log`.
- The MySQL pass needs MySQL on 127.0.0.1 as root with no password. It makes a database for the run and drops it
  after, so two runs at once do not collide. It is not parallel: parallel runs on MySQL deadlock.
- `just test --filter=Authorization` (or a path) runs only Pest on SQLite, for a quick loop while working.

## Timeouts

One setting, `FACTORY_RUN_TIMEOUT` (default 1800 seconds), decides how long a work-item run may take. Horizon's
timeout is set 30 seconds above it, the Redis queue's `retry_after` 60 seconds above it, and runs are treated as
interrupted 300 seconds after it (`FACTORY_STALE_AFTER`). A test fails if they fall out of that order.

## Errors seen

- **Page tests fail with `StrayRequestException ... :5173/__inertia_ssr` when Vite is running.** Inertia's server-side
  rendering called the Vite dev server from tests. Tests now switch SSR off in `tests/TestCase.php`.
- **`SQLSTATE[22001] Data too long for column 'summary'` on MySQL only.** An activity summary longer than 255
  characters (a long file path) failed the action. Summaries are now cut to fit.
- **Tests that pass on SQLite fail on MySQL by order.** MySQL reorders JSON object keys and returns rows with equal
  timestamps in any order. Compare JSON by key and give fixtures distinct timestamps.
- **`factory:doctor` reported the scheduler as never run though it was.** Redis returns a stored number as a string.
  Fixed in the check.
- **MySQL error 6575 when deleting a factory.** A cascade through more than 30 tables. `FactoryInstance::purge`
  deletes table by table (L10).

## Not covered

- `setup.sh`, which older notes mention, no longer exists. This page and the justfile replace it.
- The first-time steps above were written from this machine's working setup, not replayed on a clean one.
