# Laravel Software Factory: rules for agents working on this repository

These rules apply to any agent changing this code, including a factory running on this repository. The plan being
built is [_notes/plan.md](_notes/plan.md). What broke before and why is in [_notes/findings.md](_notes/findings.md)
(lessons L1 to L10). Read both before a change of any size.

## What this is

A Laravel 13 server where a project owns persistent factories: a lead agent and members, with tools, pages, work items,
scheduled jobs and an activity log. People reach it through the Vue/Inertia client, the `factory` CLI, `/api/v1` and
`/factory` in Claude Code. Agents run on the Laravel AI SDK, the Claude Code CLI or the Codex CLI.

Nothing counts as working until a check shows it: a test, a command, or a row in the database. An agent's summary of
what it did is evidence for a person, never proof (L6).

## Domain words

Keep these distinct in code, names and prose: Project, Factory (`FactoryInstance`), Agent, Conversation, WorkItem,
WorkflowRun, StepRun, ToolCall, ApprovalRequest, Decision, Page, CronJob, FactoryEvent.

## Run it

- Flock serves the app at https://laravel-software-factory.test. Never run `php artisan serve`.
- `just dev` runs the scheduler, Horizon (restarted on every file change), Reverb, Vite and the log tail.
- `just doctor` checks PHP, MySQL, Redis, Horizon, the scheduler, Reverb, each runtime agents use, and prices. Run it
  first when something looks wrong.
- `just status` shows the ports and processes. `just` lists every recipe.
- Setup steps and known errors: [docs/setup.md](docs/setup.md).

## Restart Horizon after a change (L1)

Workers keep the code, config and container bindings they started with. After changing a tool, a config key or a
constructor dependency, make sure Horizon restarted (`just dev` does it; otherwise `php artisan horizon:terminate`).
If behaviour looks impossible, suspect a stale worker first. New classes must work without a binding in
`AppServiceProvider`.

## One path for every write

- Every write goes through `app/Operations/FactoryOperations.php` with an `Actor` (a person or an agent) and is recorded
  as a `FactoryEvent`. Controllers, API endpoints, tools and jobs call the operation. None writes to the database
  directly.
- Anything a person can do, an agent can do through a tool, unless it is people-only. People-only actions check
  `Actor::isHuman()` inside the operation, not only in the controller, and have a test with an agent actor that fails.
- Tools live in `app/Tools/Platform/*`, are listed in `app/Tools/ToolRegistry.php`, and run only through `ToolExecutor`,
  which checks that the tool is registered, approved and enabled for the agent. Adding an optional parameter is not a
  version change. Bumping a version switches the tool off for every agent that has it (L2).
- Every new event kind gets a line in `MessagePresenter`.
- Every new table that hangs off a factory is added to `FactoryInstance::purge` in the same commit (L10).
- New config keys go in `config/factory.php` with a one-line comment.

## Safety

- Agents write only inside a working copy, never the live checkout or the read-only workspace. Keep `WorkingCopy`'s
  path confinement, denied names and stripped environment as they are.
- Commands from agents run only as checks a project owner set, or with a person's approval of that exact command.
- No secrets reach an agent. Never add `.env`, keys or the server environment to anything an agent reads.
- Never auto-merge, deploy, push, or run migrations against production. A person accepts every change that leaves the
  factory.
- Who decides: a project owner decides approvals (D1 in the plan). Tool permission per agent is the main gate.

## Tests

- Pest. `just test` runs every check in order and stops at the first failure: Pint, Vue types, PHPStan, the suite on
  SQLite, the suite on MySQL 8 (a database made for that run and dropped after), and the build. It prints `ok`, or
  `FAIL <step>` and at most 10 lines of `file:line what failed`. Full output is in `storage/logs/test.log`. MySQL
  has column lengths, a cascade limit and its own ordering that SQLite hides. `just test --filter=...` runs only
  Pest on SQLite for a quick loop.
- Every test file must pass when run alone (L8). Helpers more than one file uses go in `tests/Pest.php`.
- Tests never reach a model server: `Http::preventStrayRequests()` is on in `tests/TestCase.php`. Fake runtimes by
  binding a class that implements `App\Contracts\AgentRuntime`.
- Every change lands with a test at the right layer, including at least one refusal (wrong actor, wrong input, over a
  limit).
- Do not compare JSON columns or unordered query results by position.

## Before a commit

- `just test` passes.
- One behaviour per commit, its tests in the same commit, Conventional Commits (`fix(approvals): ...`).
- Commit on a feature branch. Never commit to or push `main`. Dustin pushes.
- When a phase gate in the plan passes, tick it in `_notes/todo.md` and add any new lesson to `findings.md` in the
  L-numbered style.
