# Laravel Software Factory: Todo

Reference client (unfinished example, not the build order): `/Users/dustin/projects/software-factory/apps/client`

## Goal
Open any project, run `lsf`, connect to a persistent factory, give it work, close the editor, and come back later to find the work and its history intact.

## Minimum viable factory (acceptance checklist)
- [x] Register a project through the CLI
- [x] Create more than one factory within a project
- [ ] Submit a work item to a selected factory from the CLI (`lsf run`; the browser client can do it)
- [x] Execute work through the Laravel AI runtime
- [ ] Persist the result and execution history (result is stored; event history is not)
- [x] Recover or safely reconcile interrupted execution (`lsf:reconcile`, scheduled every minute)
- [x] Reconnect and retrieve results after closing the client (browser via `lsf open`; CLI `lsf runs` and `lsf result` still missing)
- [x] Enforce project and factory authorization

## Build order (do not skip ahead)
1. [x] Project-scoped authorization and ownership
2. [x] Durable execution recovery
3. [ ] CLI work lifecycle: `lsf run`, `lsf runs`, `lsf result`
4. [ ] Authorized tools, starting with a small read-only project inspection tool
5. [x] Minimum client: three-pane Vue/Inertia page with conversations, work items and results (polling; Reverb later)

Deferred until the slice above works: Pages, themes, draggable panes, workflow designer, tool builder, Pi Durable.

---
## Next
- [ ] CLI work lifecycle: `lsf run`, `lsf runs`, `lsf result`
- [ ] Authorized tools, starting with a read-only project inspection tool
- [ ] Reverb updates instead of polling

---
## Status by area (details)

## Foundation
- [x] Laravel 13 app on PHP 8.5, MySQL, Redis, served at https://laravel-software-factory.test
- [x] Auth, Filament, Horizon, Reverb (port 8081), Sanctum, Laravel AI SDK
- [x] Pest, Pint, build and `vue-tsc` working; 63 of 63 tests pass
- [x] Seeded admin (`admin@admin.com`) with factories and seeders for all models
- [x] Renamed `tsf` to `lsf` in the project
- [x] Local models by default (Ollama `gemma3:4b`), no paid tokens
- [ ] PHPStan fully clean (2 errors remain in starter-kit config files)

## Domain model
- [x] Projects with UUID identity
- [x] Factories with lifecycle (persistent or temporary) and status
- [x] Agents with provider, model, reasoning, context, instructions and tools
- [x] Work items, workflow runs, step runs, approval requests and tools tables
- [ ] Workspaces
- [x] Conversations (own table, SDK messages) with factory UUIDs and default agents
- [ ] Link conversation messages to the runs they cause
- [ ] Event history table
- [ ] Artifacts
- [ ] Pages model (folders, HTML, updated by whom)

## API and CLI
- [x] `/api/v1` CRUD for all models, Sanctum-protected
- [x] Idempotent project registration
- [x] `lsf:token` command to issue tokens
- [x] `lsf init`, `lsf status`, `lsf factory list|create`
- [x] `POST /work-items/{id}/execute`
- [x] `PUT /agents/{id}/tools`
- [ ] `lsf run` and a CLI command to see run results
- [x] Per-user authorization (project membership, 404 for non-members, `lsf:grant`)
- [ ] Claude Code `/lsf` command
- [ ] Single factory state endpoint (busy flag, last-activity cursor)

## Execution
- [x] Queued job runs an AI step and records results, with failures recorded
- [x] Laravel AI runtime working (verified live on local Ollama)
- [x] Redis retry and job timeout set for long runs
- [x] Recovery for stuck `running` runs and `thinking` conversations (needs the scheduler running)
- [ ] Tools passed to the model, and a tool executor
- [ ] Context from the agent's context field used in prompts
- [ ] Compaction settings (start and force thresholds) on the agent's context
- [ ] Multi-step workflows with dependencies, waits and retries
- [ ] Approvals flow (the table exists, there's no UI or gate)
- [ ] Pi Durable runtime
- [ ] Scheduler, cron jobs per factory, and event-driven triggers (proactive behavior)

## Admin and realtime
- [x] Filament resources for all 8 models; panel and Horizon limited to admin emails
- [ ] Filament run viewer with results, and an action to execute a work item
- [ ] Reverb broadcasting of run progress

## Client (reference: `apps/client`)
Layout and core
- [x] Three fixed panes: work items, focus, agent conversation (no resizers yet)
- [ ] Draggable resizers that remember their sizes
- [ ] Pages as agent-written HTML in a sandboxed iframe with a CSP that blocks network access
- [ ] Page-to-agent messages (`data-send`, `lsf.send()`), labeled with the page, rate-limited, treated as untrusted input
- [ ] Hotkeys (`[` `\` `]` for panes, `/` for the message box, `,` for settings)
- [x] Browser sign-in by one-time link (no token in the browser)

Settings and controls
- [ ] Settings dialog: agent, context, model, prompt, tools, cron, approvals, activity, harness, theme
- [ ] Context bar showing context window fill, with compaction markers
- [ ] Model picker with a per-task model stack and a one-off override
- [ ] Tools list with an on/off switch each, supplied by the server (grouped, with descriptions and argument schemas)
- [ ] Cron jobs list with last run and fires per day
- [ ] Approvals list
- [ ] Activity log

Live updates
- [ ] Events stream that only triggers refetches, so a reconnect reloads persisted state (Reverb)

## Tooling and housekeeping
- [x] Work committed locally on `main`
- [ ] Push to GitHub (on hold, building first)
- [ ] `setup.sh` bootstrap script updated to `lsf` names and the fixes
- [ ] This repo's own `.lsf/` registered with `lsf init`

## Open decisions
- [x] Client location: Inertia pages in this app (decided)
- [ ] Where the four controls (context, model, tools, prompt) live: factory, agent, or both (agent for now)
- [ ] Server workspace strategy (server-owned Git checkouts first, local runner later)
