# Laravel Software Factory: Todo

Reference client (unfinished example, not the build order): `/Users/dustin/projects/software-factory/apps/client`
What we have learned, and what broke and why: [findings.md](findings.md)

## Where things stand (2026-11-25, for a handoff)

Read [plan.md](plan.md) (checkboxes ticked: `[x]` done, `[~]` partial with a status note, `[ ]` open), then
[findings.md](findings.md) (lessons L1 to L20), then this file.

- **Phases 0, 1 and 2 are done, and their gates passed.** On `main` and `origin/main`.
- **Phase 3 is built, not started.** On `main` and `origin/main` (`feature/phase-3-trial` points at the same commit):
  trial measures,
  `factory:trial-report`, the nightly triage job, the $20 daily budget, `factory:trial-start`. It also holds client
  work Dustin asked for: approvals above the message box with Yes and No, plain-English command explanations
  (`App\Support\CommandExplainer`) with the agent's own `purpose`, and team news as one card per message.
- **Day 0 waits on two things:** a notification channel on Dustin's profile (Profile, Notifications), then
  `php artisan factory:trial-start 53`. Factory 53 is the dev-team factory on the `laravel-software-factory` project
  (factory 46, the earlier trial factory, was deleted with the five Phase 2 change sets). `--dry-run` reports only the
  missing channel.
- **Decisions taken:** D1 owners only, D2 `factory pull` only, D4 this repository, D5 $5 per accepted item and $20 a
  day, D7 ntfy. Open: D3 (where checks and commands run), D6 (after the trial).
- **Risks to keep in mind:** an approved `bash` command can reach any path (L18), so read the approval card's warning;
  `just dev` restarts Horizon on any file change and kills a pipeline step in flight (L16).
- **Not built yet:** email and Slack channels, a Settings screen for a scheduled job's spec template, Phases 4 and 5.
  Budgets are `.env` values (`FACTORY_MAX_RUN_COST`, `FACTORY_MAX_DAILY_COST`) that no operation changes, so the
  change log has no budget change to record until a budget becomes a setting.
- **Phase 5 core built ahead of the trial, on `feature/meta-factory` (2026-11-26), at Dustin's request:** blueprints as
  data (seeded from `FactoryTemplates`), the meta-factory (`meta` blueprint: lead and blueprint keeper), owners per
  factory, `change_factory`, backports, upgrades and the mailbox. People reach it in Settings, Blueprints (meta-factory
  only), `/api/v1/blueprints` and `factory blueprints`. **Not built:** the eval gate (needs Phase 4's replay set), the
  owners' weekly review job, `factory configure <plan.md>`, the go-live gate and its eval cases. Blueprint
  activation needs a person only. See plan.md 5.1 to 5.7 for each item's status.
- **Then, on `feature/meta-factory-lists` (2026-11-27):** one list per agent, the blueprint focus view, `factory_registry`,
  `focus_ui`; the template-change job (G5), empty and running stages with go-live (G6), retire and restore (G1), and agent
  jobs in `app/FactoryJobs` (spin-up, graduation-check, template-change, backport, templates-scan) with Run now for the
  code-only ones. **Not built:** a Schedule button for agent jobs (cron runs on the lead only), the eval gate, the
  owners' weekly review, the go-live eval cases, and a live run of the template-change job.
- **Harnesses lined up with the video (2026-11-27):** `ToolRegistry::HARNESSES` gives every tool group a key and its
  purpose (Factory core, Agent identity, Coding tools, Pages, Workspace, Work items, Team, Factory mailbox, Meta factory,
  Factory control, Subagents, User preferences), and the Harness tab and the blueprint system view read it. Added
  `team_withdraw`, `agent_identity`, `factory_open` and `decline_template_change`.
- **Spin-up anywhere (2026-11-27, G7 to G11):** spin-up and retire ask the person a Decision for you, gated in code
  (`FactoryOperations::requireDecision`); a spin-up reports plan, init (its own working copy), install (the setup check)
  and check (agents reachable), free; `factory spin-up <blueprint> ["name"]` works in any repo after `factory init`; any
  lead can write to the meta-factory as `meta` once a person switches its Factory mailbox on; the `empty` blueprint is a
  lead alone (a person gets it as "Lead only"); names are optional; a scheduled job's run shows in its agent's
  conversation for the job, collapsed under the job's name. Owner hire and `change_factory` still use approvals.
- **Built after the handoff, on `feature/phase-3-gaps`:** pruning keeps a run copy while its change set waits for
  review, and the Review view and the change-set API show what the run cost.

## Goal

Open any project, run `factory`, connect to a persistent factory, give it work, close the editor, and come back later to find the work and its history intact.

## Minimum viable factory (acceptance checklist)

- [x] Register a project through the CLI
- [x] Create more than one factory within a project
- [x] Submit a work item to a selected factory from the CLI (`factory run`)
- [x] Execute work through the Laravel AI runtime
- [x] Persist the result and execution history (steps, results and a per-factory activity log)
- [x] Recover or safely reconcile interrupted execution (`factory:reconcile`, scheduled every minute)
- [x] Reconnect and retrieve results after closing the client (`factory open`, `factory runs`, `factory result`)
- [x] Enforce project and factory authorization
- [x] Ask a factory about a project from any folder (`factory ask`, `/factory` in Claude Code) and get an answer grounded in that project's code

## Build order (do not skip ahead)

1. [x] Project-scoped authorization and ownership
2. [x] Durable execution recovery
3. [x] CLI work lifecycle: `factory run`, `factory runs`, `factory result`
4. [x] Authorized tools, starting with a small read-only project inspection tool (done: 18 tools, workspace file tools, batch mode)
5. [x] Minimum client: three-pane Vue/Inertia page with conversations, work items and results (polling plus Reverb)

Still deferred: workflow designer, tool builder, Pi Durable.

---

## Next

0. [x] **Phase 1 gate (plan.md), passed 2026-11-25.** Five specs drafted by the lead with check criteria naming real
       checks (work items 237, 240 to 243), none rewritten by hand, all approved by Dustin. The spec panel in the work
       item pane has been used in the browser by Dustin.
       [x] **Phase 2 (plan.md): close the code loop, gate passed 2026-11-25.** On `feature/phase-2-pipeline`. Built and tested: duties, a copy per
       run, unattended tool rules (no bash, duty tools only, coding tools only for an approved spec), `show_diff`, the
       code-change pipeline one step per job, change sets, Review view with Accept, Reject and Retry, the change-set API,
       `factory review|accept|reject|pull`, time, cost and tool-call budgets, recovery that resumes a stalled run, the
       planner pausing for the person, scheduled jobs with a spec approved ahead of time, ntfy notifications, and the
       change log with its Settings tab. Five live runs reached review (findings.md). Gate: five live runs reached review, 237 failed a verify then fixed it, and Dustin accepted 240, which `factory pull` applied cleanly onto `main` with all 421 tests passing on the branch. Not built: the daily
       cost limit that pauses cron (cross-cutting), email and Slack channels, a UI for a scheduled job's spec template
       (route and operation only).
       [ ] **Phase 3 (plan.md): the two-week trial.** D4 = this repository, D5 = $5 per accepted item and $20 a day
       (Dustin, 2026-11-25). Built on `feature/phase-3-trial`: review time, manual estimate on accept, reject category,
       spec drafted, opened, edited and approved times; `factory:trial-report <factory> --from= --to=`; the nightly triage
       job with `{commits:24h}`; the daily budget that pauses cron; `factory:trial-start <factory>` (day 0 check, triage
       job, Trial log page). Day 0 waits on: a notification channel on Dustin's profile, then `factory:trial-start 53`.
1. [ ] **Prove the loop.** Pick one recurring job for this repo and run it for two weeks (see findings.md). Count work items a person accepts, time saved and mistakes caught.
2. [ ] **Browser pass.** Click through everything listed under "Not yet seen in a browser" below and fix what is wrong.
3. [ ] **Context compaction.** Thresholds are stored and shown, nothing acts on them. Small local models need it.
4. [ ] **Run tests as a tool.** Plan: named checks (`list_checks`, `run_check`, `get_check_run`), run in a disposable copy for trusted projects only, fixed commands from operator config. Then a patch tool.
5. [x] **Delete in the client.** Owners delete a conversation (agent pane), a work item (focus pane), a team member (switcher) and a factory (list), each after confirming.

---

## Status by area (details)

## Foundation

- [x] Laravel 13 app on PHP 8.5, MySQL, Redis, served at https://laravel-software-factory.test
- [x] Auth, Filament, Horizon, Reverb (port 8081), Sanctum, Laravel AI SDK
- [x] Pest, Pint, build and `vue-tsc` working; 365 tests pass on SQLite and on MySQL 9.7 locally (2026-11-25). CI runs a MySQL 8.4 job too
- [x] Seeded admin (`admin@admin.com`) with factories and seeders for all models
- [x] Renamed `tsf` to `factory` in the project
- [x] Local models by default: LM Studio `openai/gpt-oss-20b` at a 32k context (`FACTORY_AI_PROVIDER`, `FACTORY_AI_MODEL`, `FACTORY_CONTEXT_WINDOW`), Ollama also available, no paid tokens
- [x] Dashboard page removed; sign-in and registration go to `/factories`
- [x] Filament has a "Back to site" link, and the site has an Admin link for admins
- [x] PHPStan fully clean
- [x] [AGENTS.md](../AGENTS.md) rewritten for agents working on this repository, and committed (it was ignored by git)

## Domain model

- [x] Projects with UUID identity
- [x] Factories with lifecycle (persistent or temporary), status, and a theme in `settings`
- [x] Agents with provider, model, reasoning, context, instructions and tools
- [x] Work items, workflow runs, step runs, approval requests and tools tables
- [x] Workspaces: a read-only, server-owned clone of a project's committed code (`storage/app/factory/workspaces/{project id}`)
- [x] Conversations (own table, SDK messages) with factory UUIDs and default agents; empty ones are reused
- [ ] Link conversation messages to the runs they cause
- [x] Event history table (activity log)
- [ ] Artifacts
- [x] Pages model (folders at any depth, HTML, updated by whom)
- [x] Pictures on messages (private disk, per factory, random names, served only through an authorized route)

## API and CLI

- [x] `/api/v1` CRUD for all models, Sanctum-protected; integer ids only (a UUID or `8abc` is a 404)
- [x] Idempotent project registration
- [x] `factory:token` command to issue tokens
- [x] `factory init`, `factory status`, `factory factory list|presets|create|use|delete`
- [x] `factory run`, `factory runs`, `factory result`, `factory open`
- [x] `factory ask` (conversation with tools; shows the tools used) and `POST /factories/{id}/ask`, `GET /conversations/{id}`
- [x] `factory workspace [--here|--source=]` and `POST /projects/{id}/workspace` (owners: the registered remote only; admins: any source)
- [x] `factory:workspace` Artisan command for operators
- [x] `POST /work-items/{id}/execute`, `PUT /agents/{id}/tools`
- [x] Per-user authorization (project membership, 404 for non-members, `factory:grant`)
- [x] Claude Code `/factory` skill (`~/.agents/skills/factory`)
- [ ] `factory ask` cannot attach pictures
- [ ] Single factory state endpoint (busy flag, last-activity cursor); the page props cover this for the browser

## Execution

- [x] Queued job runs an AI step and records results, with failures recorded
- [x] Laravel AI runtime working (verified live on LM Studio and Ollama)
- [x] Run timeout `factory.run_timeout_seconds` (1800s); Horizon 1830s, Redis `retry_after` 1860s, stale after 2100s; conversation turns 900s; a test keeps them ordered
- [x] Retries: unreadable tool calls and provider overload (with backoff), never after a change was made; rate limits are not retried
- [x] Recovery for stuck `running` runs and `thinking` conversations (needs the scheduler running)
- [x] Tool framework: registry, executor (enabled + approved + validated + recorded), context-bound tools; the tool's exact version is matched
- [x] Tools (27, including subagents and team): pages (list, read, write, delete, move, create folder), work items (list, create), scheduled jobs (list, create, delete), settings (get, update, set theme, list models), workspace (list, read, search files)
- [x] Batch mode on the tools that can take a list (`ids`, `items`, `pages`, `jobs`, `files`, `paths`, `patterns`): all or nothing for changes, per-item errors for reads, shared size budget for reads
- [x] Tools for one-shot work-item runs (same checks as conversations)
- [x] Shared operations layer for pages, work items, cron, settings, theme, conversations (people and agents call the same code, with an actor)
- [x] Agent tool permission is the gate; only deleting a folder with content as an agent still needs approval
- [x] Cron creation limited to 3 per hour per agent; other write-tool rate limits not built
- [x] Factory presets with real agent prompts, including `repo-inspector`; the preset's prompt is copied into the agent, so older agents keep their old prompt
- [x] Model loading for local providers behind the `ModelLoader` contract: LM Studio real percent (via `lms` under a pseudo-terminal), Ollama timer plus estimate; coordinator `ModelLoaders`, state in `LoadState`
- [x] Compaction settings (start and force thresholds) stored on the agent's context
- [ ] Actual compaction (summaries) using those thresholds
- [ ] Idempotency by tool call id
- [ ] Git tools, edit and test-running tools (see Next 4)
- [ ] Workspace refresh on commit (today: run `factory workspace`)
- [ ] Multi-step workflows with dependencies, waits and retries
- [x] Approvals list and approve/deny in the client
- [ ] Approvals gate: workflow steps that wait for a decision
- [ ] Pi Durable runtime
- [x] Cron jobs per factory (scheduled prompts become work items; needs the scheduler running)
- [ ] Event-driven triggers

## Agent team (2026-11-22, branch `feature/agent-team`)

- [x] Each factory's agents are a team: one lead (the first agent) and numbered or named members, each with a handle and a lane
- [x] Team switcher at the top left of a factory page: backtick opens it, arrows and Enter or 1 to 9 pick an agent, owners add a member; `?m=<handle>` and the session remember the open agent
- [x] Conversations, settings, tools and the model picker act on the open agent
- [x] Lead tools: `list_team`, `add_team_member` (handoffs with `message_team_member` were replaced by team conversations, see below)
- [x] The lead orchestrates: once a member exists its prompt says to hand work over, and its project-reading and subagent tools are switched off (`team.lead_gives_up`); a person can switch them back on
- [x] Limits: 8 members per team, 30 handoffs per hour per factory (`config/factory.php`, `team`)
- [x] Factory list: New factory per project (name, preset, mission) and delete with confirmation for owners
- [x] Seen with a real model (`gpt-oss-20b`, 2026-11-22): lead adds members, hands work over, members answer, lead reports. A small model can still invent a member's findings: check with `read_member_conversation`
- [x] Lead control tools: `update_team_member` (lane, prompt, name, model, tools; switching a tool on needs approval), `remove_team_member` (needs approval), `read_member_conversation` (what a member was asked, answered and which tools it called)
- [x] Remove a member from the client (the lead can too, with approval)
- [x] Page evidence: a page an agent writes records the files, searches and pages it read in that turn (from its tool calls), shown on the page as "Based on …" or "Unchecked"
- [x] Member presets: `add_team_member` and the Add a member form take a preset (name, lane and prompt from `AgentPresets`)
- [x] Ground rule fixed: agents call the tool and let it report an approval, instead of waiting for one nobody asked for; stored prompts updated by migration
- [x] Unreadable tool call after a change: the agent is told which calls already ran and carries on (conversations). If that also fails, the error says in plain words what stands
- [x] A lane before a handoff: `message_team_member` refuses a member with no lane and tells the lead to set one with `update_team_member`
- [x] The answer the lead receives carries a `member_work` block: the tools the member called in that turn and the files it read, from the tool call record. The person still sees the answer alone
- [x] Members ask each other: `ask_teammate` (members only) opens a conversation between two members; the answer comes back to the asker, who carries on, and the asker reports to the lead once, after it. A member answering a teammate cannot ask on, and questions count toward the 30 handoffs per hour. Seen with a real model (`gpt-oss-20b`, 2026-11-22): the reviewer asked the tester, carried on with its answer, and the lead got one report with `ask_teammate` in the work block. The model asked only when told to: left to itself it searched for the tests with its own tools, and the lead split the work between the two members instead
- [x] Team conversations (branch `feature/agent-chat-rooms`): shared threads C-1, C-2… that several agents and people post into. `team_send` and `team_read` for every agent, mentions decide who answers, an answer with nobody named goes to whoever asked, the lead is in every one. Focus pane view with a box to post as yourself, cards in the lead's list, and a Team section in Settings (Collaboration, Conversations, Convo Prompt). The conversation prompt's built-in text is `resources/prompts/team/conversation.md`. Seen with `gpt-oss-20b`: the room opens, members read and answer, a person's @mention reaches one member. The small model still answers with "I'll start" and does no work
- [x] One messaging path: `message_team_member`, `ask_teammate`, `read_member_conversation` and the report-back job are gone. `team_send` is the only way agents talk. A member's message carries a work line (the tools it called in that turn, from the record), a failed turn is told to the conversation, a member that names everyone is treated as answering whoever asked, and a person's post that names nobody goes to whoever they named in the last 15 minutes
- [x] `team_status`: every agent sets its own one-line status (idle, working, waiting, needs-person, done, with a short text). Shown on the team card, in the status line at the top (an agent that needs the person comes first) and in `list_team`. Seen with `gpt-oss-20b`: the lead set it while waiting, the members did not set theirs
- [ ] Team conversations, still missing: the lead's catch-up job, the lead closing or renaming a conversation with a tool, an agent opening a conversation on the person's screen, links from a message to a page. With `gpt-oss-20b` members still answer "I'll start" without doing the work
- [ ] Page ownership: only the owner and the lead change a page; moving a page keeps who wrote it
- [ ] The lead stops or steers a member that is in the middle of an answer
- [ ] The lead asks the person for a decision as a question list (today it asks in plain chat)
- [ ] Shared chat rooms: several members in one conversation, answering only when addressed
- [ ] Pages per agent (pages are still shared by the whole factory)
- [ ] Handoffs from scheduled or work-item runs (a handoff needs a conversation with a person today)
- [x] Recovery reports a member turn it settled to the lead
- [x] A prompt the lead writes for a member keeps the shared ground rules under it
- [x] Deleting a factory or a conversation also removes its messages from the SDK tables

## Admin and realtime

- [x] Filament resources for all 8 models; panel and Horizon limited to admin emails
- [ ] Filament run viewer with results, and an action to execute a work item
- [x] Reverb broadcasting: every activity event tells open clients to refetch (server verified)

## Client (reference: `apps/client`)

Layout and core

- [x] Three panes: pages and work items, focus, agent conversation; draggable resizers that remember their sizes; pane toggles
- [x] Pages as HTML in a sandboxed iframe with a CSP that blocks network access
- [x] Page-to-agent messages (`data-send`, `factory.send()`), labeled with the page, rate-limited
- [x] Hotkeys (panes, message box, pages, settings letters `S M C P T R A O H ?`, Cmd+, for settings), working on every page
- [x] Cmd+K command palette
- [x] Browser sign-in by one-time link (no token in the browser)
- [x] No native `confirm()` or `alert()`: in-app confirmation dialog and toasts

Settings and controls (one popup, from any page, grouped Essentials, Core, Advanced)

- [x] Agent, Model, Context, Prompt, Tools, Cron, Approvals, Activity, Theme, Hotkeys
- [x] Theme: light, dark or system for you, plus named factory themes (`default`, `midnight`, `deep-ocean`); an agent tool can set it
- [x] Tools tab: grouped, searchable, Title / Description / Params views, one switch each
- [x] Model tab: provider and model from live catalogs (marks vision, no tools, loaded), Load now with progress
- [x] Save shows a toast (or the reason it was refused)
- [x] Context bar showing estimated window fill, with compaction markers
- [x] Harness tab: each tool group as a bundle with one switch, over the Tools endpoint (prompt section per harness, and a locked always-on Factory harness, are not built)
- [ ] Per-task model stack and one-off override (for example: use a vision model only for a picture)

Conversation and pages

- [x] Conversation picker with search, grouped by day, named from the first message
- [x] Markdown rendering (sanitized), code highlighting and copy, tables
- [x] Tool activity: a plain summary line, then each call with its arguments and a one-line result
- [x] File citations shown only when the file exists in the workspace
- [x] Copy and Create work item as actions under a reply
- [x] Pictures: paste, drop or attach up to four; thumbnails and viewer; a vision check that lists the models that can see
- [x] Model load bar in the pane while a local model loads
- [x] Approval waiting: a button and a toast with Review that open the Approvals tab; waiting ones listed first
- [x] Page tree: expand and collapse, drag and drop to move, Shift and Cmd/Ctrl multi-select, right-click menu, inline rename, duplicate, batch delete, keyboard control

Live updates

- [x] Events stream that only triggers refetches, so a reconnect reloads persisted state (Reverb)

## Not yet seen in a browser

Built and checked by tests and type checks only. Click through each and report what is wrong.

- [ ] Page tree: drag and drop, right-click menu, multi-select, rename
- [ ] Pictures: paste, drop, attach, viewer, and the vision picker buttons
- [ ] Tool activity summary and the argument and result lines
- [ ] Model load bar (Agent pane) and Load now (Model tab)
- [ ] Confirmation dialog on top of the Settings popup (cron delete)
- [ ] Conversation picker, Approvals toast and button, Save toasts
- [ ] Theme tab and named themes, Settings from a page that is not a factory

## Tooling and housekeeping

- [x] Work committed locally on `main`; Dustin pushes
- [x] `setup.sh` is gone; [docs/setup.md](../docs/setup.md) and the justfile replace it, and `just doctor` checks the stack
- [x] This repo's own `.factory/` registered with `factory init` (the project id changed after a database rebuild; check it is committed)
- [x] `justfile` with the common commands (`just`, `just dev`, `just check`, `just factory ...`)
- [x] Test leftovers and old agent prompts in the dev factory: gone with that factory, which was deleted on 2026-11-22

## Open decisions

- [x] Client location: Inertia pages in this app (decided)
- [x] Where the controls live: model, prompt, context and tools on the agent; theme on the factory
- [x] Server workspace strategy: server-owned read-only clones first. A local runner is the later option for running tests.
- [ ] Which recurring job to run for the two-week test
- [ ] Where tests run: a disposable copy on this Mac for trusted projects, a runner on the developer's machine, or a container per run
- [ ] Whether to switch models by need automatically (for example a picture uses a vision model) or leave it to the agent
