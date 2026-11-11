# Laravel Software Factory: Todo

Reference client (unfinished example, not the build order): `/Users/dustin/projects/software-factory/apps/client`

## Goal
Open any project, run `lsf`, connect to a persistent factory, give it work, close the editor, and come back later to find the work and its history intact.

## Minimum viable factory (acceptance checklist)
- [x] Register a project through the CLI
- [x] Create more than one factory within a project
- [x] Submit a work item to a selected factory from the CLI (`lsf run`)
- [x] Execute work through the Laravel AI runtime
- [x] Persist the result and execution history (steps, results and a per-factory activity log)
- [x] Recover or safely reconcile interrupted execution (`lsf:reconcile`, scheduled every minute)
- [x] Reconnect and retrieve results after closing the client (`lsf open`, `lsf runs`, `lsf result`)
- [x] Enforce project and factory authorization

## Build order (do not skip ahead)
1. [x] Project-scoped authorization and ownership
2. [x] Durable execution recovery
3. [x] CLI work lifecycle: `lsf run`, `lsf runs`, `lsf result`
4. [ ] Authorized tools, starting with a small read-only project inspection tool
5. [x] Minimum client: three-pane Vue/Inertia page with conversations, work items and results (polling; Reverb later)

Deferred until the slice above works: Pages, themes, draggable panes, workflow designer, tool builder, Pi Durable.

---
## Next
- [ ] Authorized tools, starting with a read-only project inspection tool

---
## Status by area (details)

## Foundation
- [x] Laravel 13 app on PHP 8.5, MySQL, Redis, served at https://laravel-software-factory.test
- [x] Auth, Filament, Horizon, Reverb (port 8081), Sanctum, Laravel AI SDK
- [x] Pest, Pint, build and `vue-tsc` working; 109 tests pass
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
- [x] Event history table (activity log)
- [ ] Artifacts
- [x] Pages model (folders, HTML, updated by whom)

## API and CLI
- [x] `/api/v1` CRUD for all models, Sanctum-protected
- [x] Idempotent project registration
- [x] `lsf:token` command to issue tokens
- [x] `lsf init`, `lsf status`, `lsf factory list|create`
- [x] `POST /work-items/{id}/execute`
- [x] `PUT /agents/{id}/tools`
- [x] `lsf run`, `lsf runs`, `lsf result`
- [x] Per-user authorization (project membership, 404 for non-members, `lsf:grant`)
- [ ] Claude Code `/lsf` command
- [ ] Single factory state endpoint (busy flag, last-activity cursor); the page props cover this for the browser

## Execution
- [x] Queued job runs an AI step and records results, with failures recorded
- [x] Laravel AI runtime working (verified live on local Ollama)
- [x] Redis retry and job timeout set for long runs
- [x] Recovery for stuck `running` runs and `thinking` conversations (needs the scheduler running)
- [x] Tool framework: registry, executor (enabled + approved + validated + recorded), context-bound platform tools passed to the model in conversations
- [x] Shared operations layer for pages and work items (people and agents call the same code, with an actor)
- [x] Action-bound approvals for agents (single use, expiring, only a person decides), shown in the client
- [x] Factory presets with real agent prompts (`lsf factory presets`, `--preset=`), real seed data
- [ ] Move the remaining operations (settings, cron, models) into the shared layer and expose them as tools
- [ ] Tool groups and schemas in Settings, write-tool rate limits, idempotency by tool call id
- [ ] Tools for one-shot work-item runs (only conversations use tools today)
- [ ] Workspace model (server-owned checkouts) and file/git tools
- [ ] Context from the agent's context field used in prompts
- [x] Compaction settings (start and force thresholds) stored on the agent's context
- [ ] Actual compaction (summaries) using those thresholds
- [ ] Multi-step workflows with dependencies, waits and retries
- [x] Approvals list and approve/deny in the client
- [ ] Approvals gate: workflow steps that wait for a decision, and something that creates requests
- [ ] Pi Durable runtime
- [x] Cron jobs per factory (scheduled prompts become work items; needs the scheduler running)
- [ ] Event-driven triggers

## Admin and realtime
- [x] Filament resources for all 8 models; panel and Horizon limited to admin emails
- [ ] Filament run viewer with results, and an action to execute a work item
- [x] Reverb broadcasting: every activity event tells open clients to refetch (server verified; browser not checked)

## Client (reference: `apps/client`)
Layout and core
- [x] Three fixed panes: work items, focus, agent conversation (no resizers yet)
- [x] Draggable resizers that remember their sizes, pane toggles
- [x] Pages as HTML in a sandboxed iframe with a CSP that blocks network access (human-written for now; agent-written needs tools)
- [x] Page-to-agent messages (`data-send`, `lsf.send()`), labeled with the page, rate-limited
- [x] Hotkeys (panes, message box, pages, settings letters, Cmd+, for settings)
- [x] Cmd+K command palette
- [x] Browser sign-in by one-time link (no token in the browser)

Settings and controls
- [x] Settings dialog: agent and prompt, model, context, tools, cron, approvals, activity, hotkeys, theme link
- [ ] Harness / extensions settings (not built)
- [x] Context bar showing estimated window fill, with compaction markers
- [x] Model picker (providers and local Ollama models, reasoning level)
- [ ] Per-task model stack and one-off override
- [x] Tools list with an on/off switch each, supplied by the server
- [ ] Tools grouped, with argument schemas (needs the tool executor)
- [x] Cron jobs list with last run, run now, enable and delete
- [x] Approvals list
- [x] Activity log

Live updates
- [x] Events stream that only triggers refetches, so a reconnect reloads persisted state (Reverb)

## Tooling and housekeeping
- [x] Work committed locally on `main`
- [ ] Push to GitHub (on hold, building first)
- [ ] `setup.sh` bootstrap script updated to `lsf` names and the fixes
- [x] This repo's own `.lsf/` registered with `lsf init`
- [x] `justfile` with the common commands (`just`, `just dev`, `just check`, `just lsf ...`)

## Open decisions
- [x] Client location: Inertia pages in this app (decided)
- [ ] Where the four controls (context, model, tools, prompt) live: factory, agent, or both (agent for now)
- [ ] Server workspace strategy (server-owned Git checkouts first, local runner later)
