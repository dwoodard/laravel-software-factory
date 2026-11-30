Laravel Software Factory: Spec for Proving the Loop
Nov 25, 2026 · @Dustin
How to use this spec
You are taking over a working Laravel 13 codebase whose job is to prove one thing: that a persistent agent factory finishes real work a person accepts. Build the phases below in order, and do not start a phase until the previous phase's exit gate passes.
Read in this order before changing any code:

1.  This spec, top to bottom.
2.  _notes/findings.md: what broke and why (lessons L1 to L10). These are hard-won and still apply.
3.  _notes/todo.md: the status by area. Parts of it are stale; the Current state section below says which.
4.  config/factory.php. There is no AGENTS.md yet; Phase 0 creates it.
5.  app/Operations/FactoryOperations.php (the shared operations layer, about 68 KB) and app/Tools/ToolRegistry.php.
    Rules of engagement:
    • Prove before you build. Each phase ends in a gate you can check with a command, a test or a number. No new client surface (themes, hotkeys, panes, rooms) until Phase 3 has produced its first measured result.
    • One path for people and agents. Every new write goes through FactoryOperations with an Actor, is logged as a FactoryEvent, and is exposed to agents as a tool through ToolRegistry. Never write to the database from a tool or controller directly.
    • Small, reviewable commits. One behaviour per commit, with its tests in the same commit. Run just check (Pint, PHPStan, Pest, vue-tsc) before every commit. Dustin pushes; you commit locally on a branch.
    • Check the database, not the summary. An agent's description of what it did can be wrong (L6). Every acceptance check in this spec reads state from the database or the filesystem.
    • Restart Horizon after any change to tools, config or container bindings (L1). If behaviour looks impossible, suspect a stale worker first.
    • Update the notes as you go. When a phase gate passes, tick it in _notes/todo.md and add any new lesson to findings.md in the existing L-numbered style.
    • Ask Dustin only for the decisions listed under Risks and open decisions. Everything else in this spec is decided; build it as written.
    Context and goal
    The goal of this spec is one measured result: a factory running on its own for two weeks, turning real work on a real repository into changes a person accepts, with the acceptance rate, time saved and mistakes caught written down.
    Laravel Software Factory is a self-hosted server where a project owns one or more persistent factories. A factory is a team of AI agents (a lead plus up to 8 members) with tools, a shared page tree, work items, scheduled jobs and an activity log. People reach it through a three-pane Vue/Inertia client, the factory CLI, the /api/v1 API, and a /factory skill in Claude Code. Agents run on pluggable runtimes: the Laravel AI SDK (LM Studio, Ollama, hosted providers), the Claude Code CLI and the Codex CLI.
    The long-term aim is a system that builds systems: give it a fuzzy goal and it produces a spec, assembles the agents and tools for that spec, does the work, and checks and improves its own output. That aim has three parts, and this spec builds them in order of what unblocks proof:
6.  Idea to spec. A fuzzy request becomes a work item with acceptance criteria, each tied to a check the factory can run. Today this does not exist (Phase 1).
7.  Spec to working change. A team edits code in an isolated copy, runs the checks, and hands back a reviewable diff. Today about 60% exists but the loop is not closed for unattended runs (Phase 2).
8.  Check and improve. Every run is graded against its own criteria, and the grades drive changes to prompts, tools and team shape. Today this does not exist (Phases 3 and 5).
    The project's own notes name the main risk: "No real task has gone all the way through yet." Infrastructure has grown faster than proof. This spec deliberately stops surface work and points every phase at producing that first end-to-end result.
    Definition of up and going. All of these hold at once:
    • A scheduled job fires with no person present, and a team produces a diff in its working copy.
    • The diff is checked by the project's own test command, and the result is recorded against the run.
    • A person reviews it in the client, accepts or rejects it with one action, and an accepted change leaves the factory as a branch or patch on the real repository.
    • Every step above can be reconstructed from the database: who did what, with which tools, at what cost.
    • This has happened on at least 20 real work items, with the outcomes counted.
    Current state
    The platform layer is largely built; the loop that would prove it is not. This inventory comes from reading the code at commit bf044989, not from the notes. Nothing here was executed: the review environment had no PHP, so treat every "exists" as "exists in code, run it to confirm".
    What exists
    Area
    What is there
    Key files
    State
    Domain model
    Projects, factories, agents, conversations, work items, workflow runs, step runs, tool calls, approvals, decisions, pages, cron, rooms
    database/migrations/2026_11_10_000001_create_factory_tables.php and 26 later migrations
    Built
    Operations layer
    One class every write goes through, with an Actor and an event record
    app/Operations/FactoryOperations.php, TeamRooms.php
    Built
    Tools
    39 tools in nine groups: pages, work items, cron, settings, workspace, coding, team, subagents, preferences
    app/Tools/ToolRegistry.php, ToolExecutor.php, app/Tools/Platform/*
    Built
    Read-only workspace
    Server-owned clone of committed code per project, refreshed every 300 s before a turn
    app/Workspaces/Workspace.php
    Built
    Working copy
    Writable clone per factory on branch factory/<uuid8>, secrets denied, env stripped for commands
    app/Workspaces/WorkingCopy.php
    Built, never used end to end
    Coding tools
    write_file, edit_file, bash (person approves each exact command), list_checks, run_check (owner-set commands, no approval)
    app/Tools/Platform/Coding/_, FactoryOperations::codeRun, checkRun
    Built, opt-in
    Project checks
    Up to 6 named commands per project (setup, test), owner-only, stored in factory_projects.commands
    migration 2026_11_24_020000, checksUpdate
    Built
    Runtimes
    laravel-ai, claude-cli (factory tools over MCP via factory:mcp), codex-cli; pi-durable is a stub
    app/Services/AgentRuntimes/_
    Built
    Team
    Lead plus members, lanes, team conversations (team_send, team_read), team_status, ask_person decisions, catch-up cron every 10 min
    TeamRooms.php, app/Tools/Platform/Team/*
    Built, seen working only with gpt-oss-20b
    Dev-team template
    Lead, Developer, Tester, Code reviewer on claude-cli / sonnet, coding tools on
    app/Support/FactoryTemplates.php
    Built, never run on real work
    Execution
    Work item becomes a workflow run with one ai step, queued on Horizon, recovered by factory:reconcile
    StartWorkItemRun.php, ExecuteWorkflowRun.php, Recovery.php
    Built
    Scheduling
    Cron job fires, creates a work item titled Scheduled: <name>, starts it on the lead with no person
    CronRunner.php
    Built
    Observability
    Activity log, tool-call records, traces, usage and cost report, page evidence
    TraceReport.php, UsageReport.php, Cost.php, Evidence.php
    Built; factory.prices is empty
    Client
    Three panes, settings popup, page tree, approvals, team switcher, Cmd+K
    resources/js/*
    Built, much of it never seen in a browser
    CLI
    init, factory create/use/list, run, runs, result, open, ask, workspace
    packages/factory-cli/bin/factory
    Built
    Tests
    About 300 Pest cases across Api, Auth, Factories, Settings
    tests/Feature/*
    Notes say 292 pass; unconfirmed
    What is missing for the loop
    These gaps are what stop an unattended run from producing an accepted change today. Each is assigned to a phase.
    Gap
    Why it blocks
    Phase
    No acceptance criteria on work items
    Nothing says what done means, so nothing can grade a run
    1
    A work-item run is one ai step on the lead
    Cron and CLI runs cannot hand off to team members; the todo lists "Handoffs from scheduled or work-item runs" as not built
    2
    The lead gives up its read and subagent tools once it has members (team.lead_gives_up)
    Combined with the gap above, an unattended dev-team lead can neither do the work nor delegate it
    2
    bash needs a person's approval per exact command
    An unattended run stalls on its first command
    2
    One working copy per factory, not per run
    Two runs edit the same tree; a run starts on another run's leftovers
    2
    No way to get a change out
    WorkingCopy says work leaves only "when a person takes it out"; there is no diff, patch or branch export
    2
    No review step for a change
    A person cannot see a diff with its check results and accept or reject it
    2
    No grading or outcome record
    Acceptance, rejection reasons, time and cost per item are not stored together
    3
    No compaction
    Thresholds stored, nothing acts; small models loop
    4
    Stale or conflicting claims to fix first
    • findings.md N2 and O5 say agents cannot edit code or run tests. The coding tools and checks now exist; update both.
    • The todo says job timeout is 900 s. ExecuteWorkflowRun::$timeout is 300 while ReplyToConversation is 900 and runs can take far longer with a team. Decide one number and align the job, Horizon supervisor and stale_after_seconds (1200).
    • findings.md O7 and the todo reference AGENTS.md. There is no AGENTS.md in the repository. Create it (Phase 0).
    • config/factory.php has require_approval_for (merge, deploy, migration, publish_tool), allow_generated_tools and workflow_engine_enabled. None are read anywhere (finding F4). Either wire them in or delete them.
    • default_context_window is 8192 in config. The notes say 8k caused looping and 32k fixed it. Raise the default to 32768.
    Principles and non-goals
    These decide every trade-off the phases leave open. When two rules conflict, the earlier one wins.
    Principles
9.  The loop before the platform. A feature is in scope only if the Phase 3 trial cannot run without it.
10. Strong model first, cheap model second. Prove the design on a hosted frontier model (claude-cli with sonnet, or laravel-ai with an Anthropic or OpenAI key). Only then step down to local models and record what breaks. Never debug the architecture and the model at the same time.
11. Done is a check, not a sentence. A run passes only when its acceptance checks pass in the database or on disk. An agent's summary is evidence for a person, never proof.
12. Isolation by default. Agents never write to the live checkout's files or the read-only workspace. Every run gets its own working copy and branch, and an agent with the Worktrees harness gets its own git worktree of the checkout on its own branch (decided by Dustin, 2026-11-27): the checkout's repository gains the branch, never a change to its files or to main. Nothing is merged without a person.
13. Same rules for people and agents. Every write goes through FactoryOperations with an Actor and is recorded as a FactoryEvent.
14. Authority comes from the owner, ahead of time. Unattended runs work because a project owner granted specific commands and tools in advance (the checks model), not because approvals are switched off.
15. Everything is reconstructable. For any work item, the database answers: what was asked, which agents and tools ran, what changed, which checks ran with which exit codes, who accepted, how long it took, what it cost.
16. Data over code for team shape. Templates, presets, criteria and checks are data. Phase 5 depends on the factory being able to change them without a deploy.
    Non-goals until the Phase 3 trial reports
    • New client surface: themes, hotkeys, panes, command palette entries, room features, page tree features.
    • The workflow designer, the tool builder and generated tools (allow_generated_tools stays false).
    • The Pi Durable runtime.
    • Multi-step workflow graphs with dependencies. Phase 2 adds a fixed sequence of steps, not a general engine.
    • Auto-merge or auto-deploy of any kind. A person always accepts.
    • Running agent commands outside the working copy, in containers, or on remote runners. Revisit after the trial (open decision D3).
    • Supporting more than one project in the trial. Pick one repository and stay on it.
    Concepts adopted from Tiny Software Factories
    This project already follows most of IndyDevDan's Tiny Software Factories architecture (lessons 2 to 4); what it lacks is his level-four meta-factory and a few near-the-loop features, and this spec adopts them in the phase where they first pay off. The table maps each concept to this codebase. Read it as vocabulary: the phases below use these names.
    His concept
    What it means
    Here today
    Where this spec builds it
    Human near the loop
    Agents run on their own and stop only at decision points; the person drops in, decides, leaves
    ask_person decisions, approvals, Approvals tab
    Phase 2 adds notifications so decisions reach Dustin off-screen (2.8)
    Agentic access parity
    Anything a person can do in the UI, an agent can do through a tool
    The shared operations layer with Actor
    Kept as principle 5; every new operation gets a tool unless people-only
    Small agent team
    A lead plus specialists, each with one job, one list and its own core four (context, model, prompt, tools)
    Lead, members, lanes, per-agent settings
    Phase 2 adds duties so the pipeline calls specialists directly
    Lead never does the work
    The lead manages the team: hires, tunes, interrupts, catches up on a cron
    lead_gives_up, update_team_member, teamInterrupt, catch-up cron
    Kept; the pipeline's planner is the only lead work
    Conversation contract
    Agents read every message but answer only when named
    team_send, team_read, resources/prompts/team/conversation.md
    Kept for interactive work; pipelines do not use rooms
    Durable jobs
    Re-runnable workflows of code plus agent steps for repeat work, so results are consistent
    One-step workflow runs; cron
    Phase 2 builds a job runner; the coding pipeline is its first job (2.3)
    Harness
    A bundle of tools with its own prompt section, switched on as a unit
    Harness tab over tool groups; prompt sections not built
    Phase 2 defines per-duty harnesses (2.4); Phase 5 puts them in blueprints
    Tool summaries
    A light model summarizes tool calls so a person reads sentences, not traces
    MessagePresenter fixed summaries
    Not needed for the trial; revisit after Phase 3
    Subagent budgets
    One-off subagents with their own model, prompt, tools, time and spend limits
    Time and tool-call limits
    Add a spend limit with the cost work (Cross-cutting, Cost)
    Strong orchestrator, workhorse members
    A frontier model at medium effort leads; cheaper models do the bulk
    One model per agent, chosen by hand
    Phase 4 tests this as its main config family
    Three states: template, empty, running
    A template generates an empty factory; init, configure, specialize turns it into a running one
    FactoryTemplates, AgentPresets, factory init
    Phase 5 (5.1): blueprints are the template state
    Meta-factory
    A factory whose list is templates; it creates, changes, retires and tracks factories
    Not built
    Phase 5 (5.2)
    Factory owner
    One agent per running factory that owns its change log
    Not built
    Phase 5 (5.2)
    Change log
    Append-only record per template and per factory: change, reason, decision, diff
    Activity log only
    Phase 2 starts it for factories (2.9); Phase 5 for blueprints
    Backport
    A capability proven in a running factory is ported into the template, so every new factory starts with it
    Not built
    Phase 5 (5.4), through the eval gate
    Factory mailbox
    Factory-to-factory messages over the API
    Not built
    Phase 5 (5.5)
    Liquid software
    The factory reshapes itself, down to its own UI, to fit the problem
    Themes, hotkeys, settings an agent can change
    Deferred: UI reshaping is a non-goal until the trial reports
    Where this project deliberately differs
    • Proof before features. The lessons add 13 to 14 features per level. This spec stops at the features the trial needs, then adds the meta-factory once a factory has shown it earns its cost.
    • Evals gate templates, not only a person. In the lessons a person approves a template change at a decision point. Here a blueprint change must also beat the active version on the replay set (5.3), because a person cannot see a regression across 20 future factories by reading one diff.
    • Isolation is required. The lesson runs factories locally, outside a sandbox, and says most should be sandboxed. Here agent writes never leave a working copy, and commands run only as owner-set checks.
    Phase 0: Verify and stabilize
    Phase 0 makes the existing system trustworthy enough to build on: a green suite on the real database, a stack that starts with one command, and the known security findings closed. Budget: 1 to 2 days. No new features.
    0.1 Bring the stack up and record it
    [~] Run just install, just env, just fresh, then just dev. Confirm with just status that Redis (6379), MySQL (3306), Reverb (8081) and Horizon are up. _Status: Stack checked with `just doctor` and `just status`; `just fresh` not run because it wipes local data._
    [x] Write every step that was not in the justfile, and every error hit, into a new docs/setup.md. Update or delete setup.sh (todo says it still uses old names).
    [x] Add a just doctor recipe that checks: PHP version, extensions, Redis, MySQL, Horizon running, scheduler running (a factory:cron heartbeat row newer than 2 minutes), Reverb, and each configured runtime's available(). Exit non-zero on any failure.
    0.2 Make the test suite honest
    [x] Run just test and record the real count and failures. Fix failures before anything else.
    [x] Add a CI job that runs the Feature suite against MySQL 8, not only SQLite. Lesson L10 (cascade limit 6575) was invisible on SQLite. Keep SQLite for the fast local default.
    [x] Make every test file pass when run alone (L8). Move shared helpers into tests/Pest.php or a tests/Support trait.
    [x] Add a guard test that fails if any test makes a real HTTP call to LM Studio, Ollama or a hosted provider (Http::preventStrayRequests() in the base test case).
    0.3 Close the review findings
    From findings.md, first codebase review. These are small and must be done before unattended runs exist.
    [x] F1: ApprovalController authorizes view; change to update (owner). Add tests: member gets 403 and the approval stays pending; non-member gets 404; owner succeeds. Hide Approve and Deny in SettingsDialog.vue unless canManage. This is decision D1; build the owner-only version unless Dustin says otherwise.
    [x] F2: ToolRegistry::sync sets approved = true on every sync. Only set it on insert. Update the test at ToolFrameworkTest.php:52-55 to assert a revoked tool stays revoked.
    [x] F3: Cron-started runs have no human gate. Leave cron as is, but Phase 2 guarantees nothing leaves the working copy without a person, which is the real gate. Add a test that a cron-started run cannot call any tool outside the agent's enabled set.
    [x] F4: Remove or wire require_approval_for, allow_generated_tools and workflow_engine_enabled. Recommended: delete all three now; Phase 2 adds the one real gate (accepting a change). Make ApprovalRequestController accept only approved and denied, and refuse status on store.
    [x] F5: Leave the dual-purpose ApprovalRequest table; note it in findings.md as a known wart.
    0.4 Fix the drift
    [x] Align timeouts: set ExecuteWorkflowRun::$timeout from config (factory.run_timeout_seconds, default 1800), set Horizon's supervisor timeout above it, and set stale_after_seconds to run timeout plus 300. Add a test that asserts the three are ordered.
    [x] Raise default_context_window to 32768.
    [x] Create AGENTS.md at the repo root: how to run the app, the operations-layer rule, the Horizon restart rule, the test rules, the commit rule. Keep it under 150 lines; it is for agents working on this repo, including the factory itself.
    [x] Correct findings.md N2, O5, O7 and the todo's timeout line.
    [x] Set factory.prices for every hosted model you will use, so cost is reported in dollars. Take numbers from the provider's current price list.
    0.5 Browser pass, limited
    Only the screens the loop needs: work item create and view, run result view, approvals list, activity, Settings Commands (checks), Settings Tools, the team switcher. Click each, fix what is broken, tick them in the todo. Leave the rest of the "not yet seen" list for after the trial.
    Exit gate
    • just check passes locally and in CI on both SQLite and MySQL.
    • just doctor passes on Dustin's machine.
    • F1, F2 and F4 have merged tests.
    • A person can create a work item in the browser, run it on a hosted model with read-only tools, and read the result. Record the run id in findings.md.
    Phase 1: The spec object
    Phase 1 gives every work item a definition of done: a short spec with acceptance criteria, each criterion either tied to a runnable check or marked for a person to
    
    1.1 Data model
    Add to factory_work_items (one migration):
    Column
    Type
    Meaning
    goal
    text, nullable
    One or two sentences: the outcome, in the requester's words
    scope
    json, nullable
    {"in": [string], "out": [string]}, what the change may and may not touch
    spec_status
    string, default none
    none, draft, ready; only ready items may run with coding tools
    spec_approved_by_user_id
    foreign key users, nullable
    The person who marked it ready
    source
    string, default person
    person, agent, cron, cli; who created it
    outcome
    string, nullable
    accepted, rejected, abandoned; set only by a person in Phase 2
    outcome_reason
    text, nullable
    Free text, required when rejected
    outcome_at
    timestamp, nullable
    When the outcome was set
    New table factory_work_item_criteria:
    Column
    Type
    Meaning
    id
    id

work_item_id
foreign key, cascade

position
unsigned small int
Display and evaluation order
text
string(500)
The criterion in plain words, testable by reading it
kind
string
check (a named project check must pass), review (a person or the reviewer agent judges), evidence (the run must have read or changed named files)
check_name
string(32), nullable
Required when kind = check; must exist in project.commands
check_arg
string(120), nullable
Optional argument for a parameterized check (1.2)
files
json, nullable
Paths for evidence criteria
status
string, default unknown
unknown, pass, fail; written only by the system or a person, never by an agent tool
detail
text, nullable
Exit code, output tail, or the reviewer's reason
evaluated_at
timestamp, nullable

Add the new table to FactoryInstance::purge (L10). Keep status on factory_work_items as the execution status (pending, running, completed, failed) and extend it with in_review (Phase 2).
1.2 Parameterized checks
Today a check is a fixed command such as php artisan test. Criteria need to say which tests, without letting an agent write a shell command.
[x] Allow one placeholder, {arg}, in a project command, for example test-filter = php artisan test --filter={arg}.
[x] checkRun(Actor, name, ?arg): when the command has {arg}, require an argument matching ^[A-Za-z0-9_:.\\/-]{1,120}$, pass it as a separate argv element where possible, otherwise shell-escape it with escapeshellarg. When the command has no placeholder, refuse any argument.
[x] Extend run_check with an optional arg and bump nothing: adding an optional parameter is not a version change (L2).
[x] Tests: a placeholder check runs with a safe argument; ; rm -rf /, backticks, $(), spaces and newlines are refused; a fixed check refuses an argument.
1.3 Operations
Add to FactoryOperations, each recording a FactoryEvent:
• specDraft(Actor, WorkItem, array $spec): sets goal, scope and replaces all criteria; sets spec_status = draft. Agents and people may call it. Validates: 1 to 10 criteria; at least one check criterion when the project has checks; every check_name exists; evidence paths are relative and inside the workspace.
• specApprove(Actor, WorkItem): human only, project owner or member (decision D1 also covers this). Sets ready and spec_approved_by_user_id.
• specReopen(Actor, WorkItem): human only, back to draft, clears criterion results.
• criteriaEvaluate(WorkItem, WorkflowRun): system only (Phase 2 calls it). Runs every check criterion with checkRun, evaluates evidence from the run's tool calls, leaves review as unknown. Writes status, detail, evaluated_at.
• criterionJudge(Actor, Criterion, pass, reason): human, or the reviewer agent through a tool, for review criteria only.
1.4 Tools
[x] draft_spec(work_item_id, goal, scope, criteria[]): wraps specDraft. On by default for leads.
[x] get_work_item(id): returns the item, its spec, criteria with status, and its runs. On for every agent.
[x] judge_criterion(criterion_id, pass, reason): review criteria only. Opt-in; give it to the reviewer.
[x] Extend create_work_item with optional goal, scope, criteria. An item created by an agent with criteria lands as draft, never ready.
[x] Add all to MessagePresenter so tool activity reads well in the client.
1.5 The spec-writing prompt
Add resources/prompts/spec.md, appended to the lead's prompt when it has draft_spec. It must make the lead:

1.  Restate the request as a goal in one or two sentences.
2.  Read the code enough to name the files likely involved, and put them in scope.
3.  Write 2 to 6 criteria. Prefer check criteria; use test-filter with a test name the developer will write when no existing test covers it. Use review only for what a check cannot decide (naming, clarity, docs).
4.  List what is out of scope, especially anything risky (migrations, auth, config).
5.  Ask the person with ask_person when the goal is ambiguous in a way that changes the criteria. Never invent a requirement.
    Include two worked examples in the prompt file: a bug fix and a small feature on a Laravel app.
    1.6 API, CLI and client
    [x] API: GET/PUT /api/v1/work-items/{id}/spec, POST /api/v1/work-items/{id}/spec/approve, POST .../spec/reopen. Integer ids only (L3).
    [x] CLI: factory spec <id> prints the spec; factory spec <id> --approve; factory run "<request>" --draft creates an item and asks the lead to draft its spec, then prints it for approval.
    [x] Client: the work item focus pane shows goal, scope and criteria with pass, fail or unknown badges; a person can edit criteria inline and press Approve spec. No other UI.
    Exit gate
    • On the trial repository, a person types a fuzzy request, the lead drafts a spec with at least one check criterion that names a real check, the person approves it, and the database shows spec_status = ready with the approver.
    • Do this five times on five different requests and paste the five specs into findings.md. If more than one needs heavy rewriting by the person, improve spec.md before moving on.
    Phase 2: Close the code loop
    Phase 2 turns a ready spec into a reviewed change a person can accept with one action, with no person present between start and review. Budget: 1 to 2 weeks. It replaces the single ai step with a fixed pipeline of steps, gives each run its own working copy, and packages the result as a change set.
    The key design choice: the pipeline calls agents by duty directly, step by step. It does not depend on team conversations or on the lead handing off. That sidesteps two gaps at once: work-item runs cannot hand off today, and the lead gives up its read tools once it has members. Team conversations stay for interactive work with a person.
    Failed checks and must-fix review findings both send the run back to Implement; after the third round it packages whatever it has, so a person always sees the attempt.
    2.1 Agent duties
    [x] Add duty to factory_agents: none (default), planner, developer, tester, reviewer. Keep role (lead, member) as it is.
    [x] The dev-team template sets duties: lead planner, Developer developer, Tester tester, Code review reviewer.
    [~] update_team_member and Settings, Agent can change duty (people only for now). _Status: Settings, Agent sets the duty (people only). `update_team_member` does not, since agents may not._
    [x] A factory can run a coding pipeline only when it has exactly one developer and at most one reviewer. The planner and tester are optional; when missing, their steps are skipped. Refuse to start otherwise, with a message saying which duty is missing.
    2.2 One working copy per run
    [~] WorkingCopy::forRun(WorkflowRun): root {working_copies_path}/{factory_id}/runs/{run_id}, cloned from the freshly refreshed workspace, on branch factory/wi-{work_item_id}-r{run_id}. Keep WorkingCopy::for(factory) for conversations. _Status: Run copies live at `{working_copies_path}/runs/{factory_id}/{run_id}`, outside the factory's copy, so its tools never see them._
    [x] Record base_commit (the workspace HEAD sha) on factory_workflow_runs at prepare time.
    [x] Coding tools resolve their copy from ToolContext->stepRun when present, else the factory copy. Add a test that two concurrent runs never see each other's files.
    [x] destroy() must accept the new path shape; keep the strict checks (digits only, directly under the expected parent).
    [~] factory:workspaces:prune deletes run copies whose run finished more than 14 days ago and whose change set is not pending_review. _Status: Prunes run copies finished more than 14 days ago; it does not yet spare one whose change set is still pending review._
    2.3 The pipeline
    A run created from a ready work item gets these steps in factory_step_runs, in order. Each step_key is unique per run, so repeated steps carry a number.
    Step key
    Who
    What it does
    Passes when
    prepare
    System
    Refresh the workspace, create the run copy, record base_commit, run the setup check if the project has one
    Copy exists and setup exits 0
    plan
    Planner agent
    Reads the spec and the code, writes a short plan (files, approach, test to add) as the step output. Read-only tools only
    Output is non-empty
    implement-N
    Developer agent
    Makes the change with read_file, search_files, edit_file, write_file, run_check, show_diff
    Agent finished its turn
    verify-N
    System
    Runs criteriaEvaluate: every check and evidence criterion
    All non-review criteria pass
    test-N
    Tester agent, optional
    Adds or strengthens tests for the change, then reruns checks
    Agent finished; verify reruns after it
    review
    Reviewer agent
    Reads the diff and the spec, judges each review criterion with judge_criterion, writes must-fix findings
    Agent finished; findings stored
    package
    System
    Builds the change set (2.5) and sets the work item to in_review
    Change set row exists
    Rules:
    • If verify-N fails, the pipeline starts implement-(N+1) with the failing criteria and the last 60 lines of each failing check's output in the prompt. At most 3 implement rounds (factory.pipeline.max_rounds). After the last failure, still package the change, mark the run completed_with_failures, and put it in review so a person sees the attempt.
    • If the reviewer marks any finding must-fix, run one more implement round with the findings, then verify and review again. Count it against the same round limit.
    • A diff with zero changed files after implement-1 ends the run as no_change, with the developer's explanation as the result. Do not package.
    • Every agent step prompt is built by a single PipelinePrompts class from: the spec, the plan (when present), the previous round's failures, and the step's own instructions file in resources/prompts/pipeline/. Never paste the whole conversation history between steps.
    Build it as a durable job, not a special case. Implement a small Jobs layer: a job definition is a PHP class listing its steps, each step either system (code) or agent (a duty plus an instructions file), with its pass rule and its next step on pass and on fail. ExecuteWorkflowRun runs any job definition. The coding pipeline is job code-change, the first one. Phase 5 adds factory-spin-up, blueprint-change and backport on the same runner. Repeat work belongs in jobs: code makes it consistent, agents do only the parts that need judgment.
    2.4 Unattended tool rules
    [x] Inside a pipeline step, bash is never offered, whatever the agent's settings. Commands run only through owner-set checks (run_check, including the parameterized ones from 1.2). This removes the per-command approval stall.
    [x] Add a read-only show_diff tool: git diff {base_commit} plus untracked files in the run copy, truncated at 6000 characters with a file list. No approval.
    [x] Pipeline steps never get team, cron, settings, preference, page-delete or subagent tools. Define the allowed set per duty in config/factory.php under pipeline.tools.
    [x] ask_person stays available to the planner only. If the planner asks, the run pauses in waiting and resumes when the decision is answered (the decision system already exists). Developer, tester and reviewer cannot pause a run.
    2.5 Change sets
    New table factory_change_sets:
    Column
    Meaning
    workflow_run_id, work_item_id, factory_id
    Links
    base_commit, branch
    Where the change starts and the branch in the run copy
    patch_path
    git format-patch output (one commit, message from the work item title and goal) stored on the private disk
    files_changed, insertions, deletions
    From git diff --numstat
    criteria_summary
    JSON snapshot of every criterion's status and detail at package time
    review_findings
    The reviewer's output
    status
    pending_review, accepted, rejected, superseded
    decided_by_user_id, decided_at, decision_reason
    The person's call
    applied_ref
    Set when exported (2.6)
    [~] The package step commits all changes in the run copy as one commit, then writes the patch. Refuse to package changes touching denied names (.env, keys) or paths outside scope.in when scope is set; mark that as a failed criterion instead. _Status: Packages anyway and records a failed scope criterion instead of refusing, so the person sees the attempt; secret files are never in the patch._
    [x] Cap a change set at 2000 changed lines (factory.pipeline.max_diff_lines); above it, package anyway but flag it as too large to review.
    [x] Add the table to FactoryInstance::purge (L10).
    2.6 Review and export
    [~] Client: a Review view on the work item: the spec, criteria with badges, the plan, the diff (file list plus unified diff, syntax highlighted), reviewer findings, cost and duration. Buttons: Accept, Reject (reason required), Retry with note (starts a new run with the note added to the spec). _Status: Built; the diff is coloured by line, not syntax highlighted, and cost is not shown yet._
    [x] changeSetDecide(Actor, ChangeSet, accept, reason) in FactoryOperations, human only, owner per D1. Sets the change set status and the work item outcome, outcome_reason, outcome_at.
    [x] Export, decision D2. Build option A now: factory pull <work-item> downloads the patch and runs git am --3way onto a new branch factory/wi-<id> in the person's local checkout, refusing when the tree is dirty. Option B (server pushes the branch to the registered remote) waits for D2.
    [x] API: GET /api/v1/work-items/{id}/change-set, GET .../change-set/patch, POST .../change-set/decide.
    [x] CLI: factory review <id> prints the summary and the diff, factory accept <id>, factory reject <id> --reason=....
    2.7 Budgets, failure and recovery
    [x] Per run limits in config: wall time (run_timeout_seconds, 1800), tool calls per step (60), and cost (max_run_cost_usd, default 2.00, enforced from Cost after each model call). Exceeding any limit stops the run, packages what exists, and records which limit hit.
    [x] Each step is idempotent and resumable. Recovery resumes a stuck run at its first step that is not completed, rerunning it from scratch (system steps) or with a note that the previous attempt was interrupted (agent steps).
    [x] Retries follow the existing rules (L6): retry unreadable tool calls and overload, never after a change was made in that step, never on rate limits.
    [~] Cron jobs gain an optional work_item_template (goal, scope, criteria). When set, the fired work item is created ready and runs the pipeline. When not set, the item is created draft and waits for a person to approve its spec: this is the human gate for unattended work (closes F3). _Status: Operation, route and tests built; no Settings screen yet._
    2.8 Near the loop: notifications
    The factory only runs without Dustin if it can reach him when it needs him. Today a decision waits in the client until someone opens it.
    [~] One Notifier with three drivers, picked per user in Settings: email (Laravel mail), Slack incoming webhook, and ntfy.sh (a push to a phone, no account needed). Start with whichever Dustin picks (D7); build the interface so others drop in. _Status: ntfy only; email and Slack not built. The interface takes more channels._
    [x] Notify on exactly four events: a spec waiting for approval, a change set waiting for review, a decision from ask_person, and a run stopped by a budget. Never on progress.
    [x] Each notification carries one line of what is waiting and a one-time sign-in link straight to it (the LoginLinks service already exists).
    [x] Batch: at most one notification per 15 minutes per user; later events in the window go into the next one as a count.
    [x] Quiet hours per user (default 22:00 to 07:00 local) hold notifications until the morning.
    2.9 Factory change log
    The activity log records everything; the change log records only the changes to how a factory works, so a person can see why it behaves differently today than last week.
    [x] New table factory_changes, append-only: factory_id, kind (prompt, tools, model, duty, checks, budget, blueprint_upgrade), subject (agent or project), before and after (JSON), reason (required text), decided_by (user or agent with approval), created_at. No updates, no deletes except FactoryInstance::purge.
    [~] Write a row from every operation that changes those settings: agentSettingsUpdate, teamUpdate, checksUpdate, tool switches. A person changing a prompt in Settings is asked for a one-line reason (optional for people, required for agents). _Status: Written for prompt, model, tools, duty and checks; budget changes are not logged yet._
    [x] Settings gets a Changes tab: newest first, each row with its diff. The trial's week-1 changes (3.4) must appear here, which is how the report cites them.
    Exit gate
    • On the trial repository, with a hosted model, 5 different ready work items each run from prepare to package with no person between, and each produces a change set a person can accept or reject in the client.
    • At least 1 of the 5 includes a failed verify followed by a successful fix round.
    • factory pull applies an accepted change cleanly onto a local branch, and the project's tests pass there.
    • Feature tests cover: the step order, the round limit, no_change, the scope refusal, two concurrent runs, recovery mid-pipeline, and that bash is absent in pipeline steps.
    Phase 3: The two-week trial
    NOT PLANNED (Dustin, 2026-11-30). Kept for the record only. Do not start a trial or suggest one; factory:trial-start is removed.
    Phase 3 answers the question in findings.md: is the factory earning its complexity? It runs the Phase 2 pipeline on real work for 14 days on one repository, on a hosted model, and ends with a written report and a go or stop decision. Budget: 2 days of building, then 14 days of running with about 20 minutes a day from Dustin.
    3.1 Choose the repository and the work
    • Repository (decision D4). Recommended: this repository itself. It has a Pest suite, Pint, PHPStan and a real backlog in todo.md, and Dustin knows it well enough to judge changes fast. The factory only ever edits a copy, so dogfooding is safe. Alternative: a smaller production Laravel app with good tests.
    • Checks to set in Settings, Commands before day 1: setup (composer install --no-interaction && cp .env.example .env && php artisan key:generate), test (php artisan test --parallel), test-filter (php artisan test --filter={arg}), lint (./vendor/bin/pint --test), stan (./vendor/bin/phpstan analyse --memory-limit=1G). Adjust to what actually runs in a stripped environment; the run copy has no .env and no database settings, so tests must run on SQLite in memory.
    • Two sources of work, run side by side:
    1.  Backlog. Dustin writes 2 to 3 requests a day from real needs (todo items, bugs, small features), as fuzzy as he would naturally write them. The lead drafts specs; Dustin approves; the pipeline runs.
    2.  Nightly triage. A cron job at 02:00 reads commits from the last 24 hours and the open todo items, and drafts up to 3 work items with specs (source = cron, spec_status = draft). Each morning Dustin approves, edits or dismisses them. This tests idea-to-spec without a person writing the idea.
        • Size: aim for 20 to 40 work items over the 14 days. Small and medium only; nothing that needs a migration on production data, auth changes or new dependencies, unless the spec says so explicitly.
        3.2 What to record
        Most of this already exists in runs, steps, tool calls and cost. Add only what is missing.
        [x] review_opened_at on change sets, set when a person first opens the Review view. Person review time = decided_at - review_opened_at.
        [x] On Accept, an optional field: "How long would this have taken you by hand?" in minutes. Stored as manual_estimate_minutes. On Reject, a required reason picked from a short list (wrong goal, wrong approach, broken, incomplete, too large, other) plus free text.
        [x] A factory:trial-report --from= --to= Artisan command that prints the metrics below as a Markdown table and writes it to a page in the factory, so it is visible in the client.
        [~] A daily note: Dustin adds one or two lines to a Trial log page each day (what surprised him). The factory does not write this page. *Status: Built: `factory:trial-start` makes the Trial log page. Not run yet.*
        3.3 Metrics
        Metric
        Definition
        Target to continue
        Acceptance rate
        Accepted change sets / change sets decided
        At least 50%
        First-pass rate
        Runs whose verify-1 passed / runs
        Reported, no target
        Rounds per run
        Mean implement rounds
        At most 2.0
        Spec edit rate
        Specs Dustin changed before approving / specs approved
        At most 40% by week 2
        Person minutes per accepted item
        Spec review + change review, median
        Less than half of the median manual estimate
        Cost per accepted item
        Total run cost of the trial / accepted items
        Dustin sets the ceiling (D5); suggest $5
        False pass
        Criteria all passed but rejected as broken or wrong
        At most 10% of decided
        Escaped defect
        Accepted change reverted or fixed within 14 days
        Count and describe every one
        Triage hit rate
        Cron-drafted items approved / drafted
        Reported, no target
        3.4 Running the trial
        • Day 0: confirm just doctor, checks set, dev-team factory created from the template on a hosted model, the triage cron job created, factory.prices set.
        • Daily: approve or edit drafted specs, submit backlog requests, review change sets within 24 hours, write the trial log line.
        • Do not change prompts, tools or the pipeline during week 1. Collect failures. At the end of day 7, make at most three changes, each written in findings.md with the evidence that motivated it. Then run week 2 unchanged.
        • Stop early if: two escaped defects reach main, cost exceeds twice the D5 ceiling, or any agent writes outside its run copy. Each is a bug to fix before resuming.
        3.5 The report
        At day 14, write _notes/trial-1.md with: the metrics table for each week, every rejected item with its reason, every false pass and escaped defect, the three week-1 changes and whether they helped, a list of the ten most common failure patterns from the tool-call records, and a recommendation.
        Exit gate
        • The report exists and Dustin has made the call (D6): continue to Phase 4, change the design and rerun, or stop.
        • Continue only if acceptance rate is at least 50% in week 2 and person minutes per accepted item is under half the manual estimate. Otherwise, the next step is a design change informed by the report, not Phase 4.
        Phase 4: The model ladder
        Phase 4 finds the cheapest model mix that keeps the trial's acceptance rate, by replaying past work instead of waiting for new work. Budget: 1 week. It also builds compaction, which small models need.
        4.1 A replay set from the trial
        [ ] factory:eval-set:build: for every trial work item with a decided change set, store an eval case: base_commit, the approved spec and criteria, the outcome, and, for accepted items, the accepted patch as the reference.
        [ ] For each accepted case, derive one hidden check: the tests the accepted patch added or changed, run with test-filter. The agent under evaluation never sees it. This catches "passed its own criteria but did the wrong thing".
        [ ] Store cases in factory_eval_cases; never delete them. They are the regression suite for every later change to prompts, tools, pipeline or model.
        4.2 Replay runner
        [ ] factory:eval run --set=trial-1 --config=<name> replays each case: a fresh run copy at base_commit, the stored spec, the full pipeline, no person. Runs go to a separate factory flagged eval so they never appear in the work list.
        [ ] A config is a named mapping of duty to runtime, provider and model, for example planner: claude-cli/sonnet, developer: laravel-ai/lmstudio/qwen-coder-32b, reviewer: claude-cli/sonnet.
        [ ] Score per case: own criteria pass (yes or no), hidden check pass (yes or no), rounds, cost, wall time, tool calls. Report per config: hidden-check pass rate, mean cost, mean time, and the failure categories.
        [ ] Run each config 3 times; report the spread. Small models vary a lot between runs.
        4.3 Configs to try, in order
        Config
        Planner
        Developer
        Tester
        Reviewer
        A, baseline
        Hosted strong
        Hosted strong
        Hosted strong
        Hosted strong
        B
        Hosted strong
        Hosted mid-size
        Hosted mid-size
        Hosted strong
        C
        Hosted strong
        Local 30B-class coder
        Local 30B-class coder
        Hosted strong
        D
        Local 20B (gpt-oss-20b)
        Local 30B-class coder
        Local coder
        Local 20B
        Accept a cheaper config when its hidden-check pass rate is within 10 points of A and its false-pass rate does not rise. Expect D to fail; its failure list is the work list for local-model support.
        4.4 Compaction
        Thresholds are stored on the agent's context and shown in the client; nothing acts on them (O4).
        [ ] In each runtime's turn loop, estimate tokens after each tool result. At the start threshold, replace the oldest tool results with one-line summaries (tool, arguments, outcome, paths), keeping the last 6 tool results whole. At the force threshold, also summarize earlier assistant text into a single "so far" note.
        [ ] Never compact the spec, the plan, the step instructions or the latest failure output.
        [ ] Record each compaction as a FactoryEvent with tokens before and after.
        [ ] Pipeline steps already keep context small (2.3 builds a fresh prompt per step); compaction mainly matters for long implement steps and conversations.
        4.5 Local-model guardrails from the lessons
        • Default context 32k; refuse to start a pipeline step on a model under 16k.
        • No numbers as targets in prompts ("about ten tool calls" became a target, L6). Use limits enforced by code instead.
        • No placeholder examples that could become real names (the "Vehicle" folder). Examples in prompts use clearly fake markers.
        • A tool-call budget per step enforced in ToolExecutor, with a clear message on the last allowed call.
        Exit gate
        • A replay report for configs A to D, 3 runs each, in _notes/eval-1.md.
        • The default model mix for new dev-team factories is set to the cheapest config that passed 4.3's rule, in FactoryTemplates.
        • Compaction works on a recorded long conversation, shown by a test that replays it and stays under the window.
        Phase 5: The meta-factory
        Phase 5 builds the factory that builds factories: blueprints as the template state, a meta-factory that keeps them, an owner agent per running factory, backports that make every new factory start stronger than the last, and an eval gate on every change. Budget: 3 to 4 weeks, started only after a passing trial. It depends on two things already built: criteria that grade a run (Phase 1), and a replay set that grades a change to the factory itself (Phase 4).
        5.1 Blueprints: the template state
        A factory has three states. A blueprint is the template. Spinning one up gives an empty factory: a team with tools and no mission. Configuring and specializing it against a project and a problem gives a running factory. Today the template state lives in PHP constants (AgentPresets, FactoryTemplates), so no agent can change it without a deploy.
        [~] New table factory_blueprints: _Status: Built with key, version, status (draft, active, retired; no candidate until the eval gate exists), cloned_from and a body of mission, runtime, model, lead duty, prompt and tools, an owner section, and members. Harnesses, job definitions, pipeline settings, prompt files, cron jobs and required checks are not in the body yet._ key, version, status (draft, candidate, active, retired), cloned_from (key and version), and a JSON body: agents (name, duty, lane, runtime, model, prompt), harnesses (tool bundles with their prompt sections), job definitions enabled, pipeline settings (rounds, budgets), prompt files (spec, step instructions, conversation contract), cron jobs with work item templates, and required project checks.
        [x] Seed version 1 of dev-team from the current constants and the Phase 4 model choice. Seed meta (5.2) the same way. The constants remain only as seeds.
        [x] A blueprint change log, the same shape as the factory change log (2.9): every version records what changed, why, who decided, and the diff. Append-only.
        [x] A factory records blueprint_key and blueprint_version at creation. _Status: In settings.blueprint; factories made from a template before this count as its version 1. Upgrade is MetaFactory::upgrade, in Settings, Blueprints, the API and `factory blueprints upgrade`._ Upgrading a running factory to a newer version is a person's action that shows the diff first and writes a blueprint_upgrade row to the factory change log.
        [~] The lifecycle has three commands. _Status: init exists and spin_up_factory makes an empty factory from a blueprint; `factory configure <plan.md>` is not built._, matching the three states: factory init (exists: registers the project), factory configure <plan.md> (spins up an empty factory from a blueprint and has the lead apply the plan: mission, lanes, checks to ask the owner for, cron jobs), and specialize, which the factory owner does over time (5.2).
        5.2 The meta-factory and its team
        The meta-factory is a factory like any other, flagged kind = meta, one per server. Its list is blueprints and running factories, not code. One agent, one job:
        Agent
        Its one job
        Its list
        Tools beyond the basics
        Lead
        Talks to Dustin, hires and tunes the team, raises decisions
        Conversations, decisions
        Team tools, ask_person, mailbox
        Blueprint keeper
        Creates, changes, clones and retires blueprints, always through jobs
        Blueprints and their change logs
        read_blueprint, propose_blueprint, run_job for blueprint-change and factory-spin-up
        Factory owner, one per running factory
        Owns that factory's configuration: reads its outcomes, proposes changes, keeps its change log honest, spots backports
        That factory's change log and outcomes
        read_outcomes, read_factory_settings, propose_factory_change, propose_backport, mailbox
        [x] Only the lead hires owners, and only with a person's approval through a decision, as today for remove_team_member.
        [x] An owner works on its factory through the operations layer with an Actor scoped to that factory. It never edits code in the factory's project; that stays the job of the running factory's own team.
        [ ] Each owner runs a weekly factory-review job: read the last week's outcomes (rejections with reasons, false passes, budget stops, failure categories from tool calls), then either propose up to three configuration changes, each citing work item ids, or report "no change". A proposal without citations is refused.
        [~] A proposed factory change is a decision for Dustin. _Status: change_factory asks for a person's approval of the exact change in the meta-factory, then writes it and its change log row in the owned factory. The approval card shows the change and the reason, not the before and after side by side._, delivered by notification (2.8), showing before, after and the cited outcomes. Accepting it writes the change and its row in the factory change log.
        5.3 The eval gate
        [ ] A draft blueprint becomes a candidate automatically when factory:eval run on the full eval set, with that blueprint, scores at least as well as the active version on hidden-check pass rate and false-pass rate, at no more than 120% of the cost. Otherwise it stays draft with its scores attached.
        [ ] A person promotes a candidate to active in the client, seeing the eval comparison and the blueprint diff side by side. Promotion never changes running factories; it changes what new factories and explicit upgrades get.
        [ ] Accepted work keeps feeding the eval set, so the bar rises as real work accumulates. Cap the set at the 200 most recent cases plus any case marked pinned.
        5.4 Backports: every factory starts stronger
        A backport carries something proven in one running factory into its blueprint, so the next factory starts with it. This is how the work compounds.
        [~] When an owner sees a change in its factory's change log that improved outcomes. _Status: propose_backport exists; the 10-item evidence rule is the owner's prompt, not enforced in code._ over at least 10 work items (acceptance rate or rounds per run, compared with the 10 before), it calls propose_backport(change_ids, rationale).
        [~] The meta-factory lead hands it to the blueprint keeper, which runs the backport job. _Status: the owner's backport drafts the new version directly (no job, no eval gate); checks and mission changes are refused as project-specific, a model change as team-wide._: draft a new blueprint version containing the change, then the eval gate, then a decision for Dustin. Changes that are specific to one project (a check name, a file path in a prompt) are refused with a message saying so.
        [x] Capabilities that need code (a new tool or harness) cannot be backported as data. _Status: The template-change job (TemplateChanges): request_capability drafts a work item in the builder factory a person chose, its lead drafts the spec through the mailbox, the change set decision moves the job, land_capability drafts the blueprint version once the tools are on the server, and activation finishes it. Steps: draft, build, review, ask, land, activate. Landing is gated in code on a decision the person answered yes (human near the loop): the first land_capability asks and stops, the tool refuses while it waits, and a no leaves it unlanded. The card shows detected, drafted, built, asked, approved, promoted._ The keeper writes a work item for the dev-team factory on this repository, describing the tool; once that change is accepted and deployed, the keeper adds the tool to the blueprint's harness as a normal blueprint change.
        5.5 Factory mailbox
        [x] Three tools for leads and owners: mailbox_send(factory, message), mailbox_list(), mailbox_read(id). A message lands in the target factory's lead conversation as a post from that factory, and its answer returns to the sender's mailbox.
        [x] Same server only for now, through FactoryOperations with an Actor naming the sending factory. Across servers waits until a second server exists.
        [x] Limits: 20 messages per factory per hour, and a mailbox message never carries tool permissions, approvals or decisions. A factory cannot tell another to do something its own person has not allowed.
        5.6 Spinning up new factories
        [~] The factory-spin-up job: pick a blueprint. _Update: a spun-up factory now starts empty and runs no work (no runs, no cron) until a person marks it live (FactoryOperations::goLive, the page banner, `factory live`). The graduation-check job reports which empty factories are ready._ _Status: spin_up_factory with a person's approval before it is created; hiring the owner is a separate, approved step. No go-live decision yet._, create an empty factory in a project, hire its owner, then wait. Two decisions for Dustin: before creating it, and before it goes live (its first cron job enabled or first work item run).
        [ ] Configure comes from a plan, never from a single prompt. The keeper drafts the plan as a page with Dustin (mission, problem class, lanes, checks the owner must set, cron jobs, criteria templates), and the lead of the new factory applies it.
        [ ] A new running factory must have at least 3 eval cases with hidden checks, written by its owner and approved by Dustin, before going live. No eval cases, no go-live.
        [x] Generated tools stay off. A factory that needs a capability no tool provides gets it as a collection (5.8, C1) or through the code path (5.8, C2).
        5.7 Limits that never relax
        • Agents never grant themselves or another agent a tool, a check, or a higher budget.
        • Nothing a keeper or owner writes takes effect without a person's decision, and blueprint changes also need the eval gate.
        • Every blueprint and factory change is in an append-only change log and is reversible: retiring a version and reactivating the previous one is one action.
        5.8 Two paths for a new harness
        Added 2026-11-26, from comparing the meta-factory video's notes harness with ours. His templates are separate apps, so the meta agent writes a harness into one template and a single yes lands it, affecting only factories made from that template later. Ours share one server, so a harness is server code that every factory runs, which needs a full review, goes through five gates (spec, change set, pull, land, activate), and reaches every new agent. These three changes close that gap as far as one shared server allows. Decided by Dustin, 2026-11-26.
        [x] C1. Harnesses that only store records are data. _Status: Built: app/Operations/Collections.php. Each collection has its own four tools named after it (notes_save, notes_list, notes_read, notes_delete; app/Tools/CollectionTool.php, typed from its fields, grouped under its name), its own Settings tab with a card per record, a hotkey (its first letter when free, else W Q F Z) and a Cmd+K entry; the shared collection_* tools are gone (2026-11-27). Earlier: a blueprint's collections key (the lead gets the tools with it), applied when a person starts or upgrades a factory, and Settings, Collections with a person's delete. Not in /api/v1 or the factory CLI yet. A collection a blueprint drops is kept with its records._ A collection is a named set of records whose fields are defined as data (name, type, required). One reviewed piece of platform code turns a collection definition into its save, list, read and delete tools and a Settings tab, all through FactoryOperations and recorded as FactoryEvents. A blueprint's harnesses can name collections. The keeper drafts a collection definition (for example Notes: title, markdown body, author), Dustin says yes once, and factories spun up from that blueprint have it with no code and no deploy. Agents define fields, never code, so "generated tools stay off" still holds. Records hang off a factory, so the table goes into FactoryInstance::purge (L10).
        [x] C2. Harnesses that need code take one yes instead of three. _Status: Built as a direct template change: build_capability opens it in the meta-factory's copy, the keeper writes it with the coding tools, submit_capability runs every no-argument check but setup (a failure stops it there) and asks one Decision with the diff and checks on the card. A yes accepts it; `factory blueprints pull <id>` puts it on a branch; once its tools are on the server it lands and activates in the yes-sayer's name with no second question. A no sends it back to the keeper. The builder route stays for changes too large to write this way._ The keeper writes the change itself in a run copy of this repository (the meta-factory is already in this project), runs the project's checks, and asks one Decision with the diff and the check results on the card. That yes accepts the change set and lands the blueprint version in one step. Pulling the change onto the server stays Dustin's. This replaces the builder-factory route in 5.4 for harness changes.
        [x] C3. New tools are off by default. _Status: ToolRegistry::CORE is what '*' means; every other tool (ToolRegistry::optional) starts off unless a blueprint, preset or person turns it on._ A tool added to ToolRegistry reaches an agent only when the blueprint its factory was made from names it, even when config('factory.default_tools') is '*'. Today FactoryInstance::defaultToolIds gives every new agent every tool not on an exclusion list, so a deployed harness would reach all new agents. Existing agents keep the tools they have.
        Exit gate
        • An owner proposes a configuration change from real outcomes, Dustin accepts it, and the next 10 work items match or beat the previous acceptance rate.
        • That change is backported: it passes the eval gate, Dustin promotes it, and a factory spun up afterwards has it from the start.
        • The meta-factory spins up one new running factory for a different job on the trial repository; its eval cases pass, and it completes 5 real work items with at least 3 accepted.
        • In the meta-factory lead's chat, Dustin asks for a notes harness. The keeper drafts it as a collection, Dustin says yes once, and a Notes factory spun up afterwards shows Notes in Settings and its agents can save, list, read and delete notes, with no deploy. A factory from another blueprint does not get the notes tools.
        Cross-cutting requirements
        These apply to every phase. A phase does not pass its gate if it breaks one of them.
        Safety and isolation
        • Agents write only inside a working copy: the factory copy for conversations, the run copy for pipelines. Keep WorkingCopy's path confinement, denied names and stripped environment exactly as they are, and extend the tests to the run copy.
        • Commands from agents run only as owner-set checks inside a pipeline, or with a person's per-command approval in a conversation. Nothing else executes.
        • Checks run on the code an agent wrote, so they can execute anything that code does. Keep the existing rule that an owner sets checks only for a project they trust, and show that warning on the Commands settings screen. Containers or a separate runner are decision D3, after the trial.
        • No secrets reach an agent: the run copy has no .env, commands get no server environment, and tool output is scanned for strings matching the app key and any configured provider key before it is returned; matches are replaced with [redacted].
        • Network egress from checks is not blocked today. Record it as a known risk; D3 covers it.
        Permissions
        • Tool permission per agent remains the main gate. Pipeline steps narrow it further by duty (2.4).
        • People-only actions: approving a spec, deciding a change set, setting checks, changing duties, promoting blueprints. Each is enforced in FactoryOperations with Actor::isHuman(), not only in the controller, and has a test with an agent actor that fails.
        • Owner versus member for these actions is decision D1. Until decided, owner only.
        Cost
        • Every model call records tokens; factory.prices turns them into dollars. Unknown prices show tokens and raise a warning in just doctor.
        • Three limits: per run (2.7), per factory per day (max_daily_cost_usd, default 20), and per eval run (max_eval_cost_usd). Hitting a daily limit pauses that factory's cron jobs and posts a notice to the activity log.
        • The usage report groups cost by work item, duty and model, so Phase 4 can compare configs.
        Observability
        • For any work item, one page in the client and one CLI command (factory trace <work-item>) show: spec and approver, each step with agent, model, duration, cost and status, each tool call, each check with exit code and output tail, the diff, the decision. Build on TraceReport.
        • Every new event kind gets a line in MessagePresenter so it reads in plain words.
        • Activity events stream over Reverb as refetch signals only, as today (no payloads over the socket).
        Operability
        • Horizon restarts after deploys and config changes are part of just dev and documented in docs/setup.md (L1).
        • Every new class works without a manual binding in AppServiceProvider.
        • Every table that hangs off a factory is added to FactoryInstance::purge in the same commit (L10).
        Testing and definition of done
        Every change lands with tests at the right layer, and a phase is done only when its exit gate is met with evidence written into findings.md. Tests use fakes for models; live models appear only in the smoke runs and the trial.
        Test layers
        Layer
        What it covers
        How
        When it runs
        Unit
        Pure logic: criteria validation, check argument escaping, diff stats, budget math, prompt assembly
        Pest, no database
        Every commit
        Feature
        Operations, tools, controllers, jobs, the pipeline state machine, authorization
        Pest with a fake AgentRuntime that returns scripted tool calls and text
        Every commit, SQLite and MySQL in CI
        Git fixture
        Working copies, run copies, show_diff, packaging, git am export
        A tiny fixture repository built in a temp folder per test, with its own fixed test check (sh -c 'exit 0' or a scripted failure)
        Every commit
        Smoke
        One real work item through the whole pipeline on a hosted model
        just smoke, against a fixture Laravel app checked into tests/fixtures/app
        Before each phase gate, by hand; never in CI
        Replay
        The eval set (Phase 4 on)
        factory:eval run
        Before promoting any blueprint, and weekly
        The scripted runtime
        Build a ScriptedRuntime implementing AgentRuntime, registered only in tests. A test gives it a list of turns, each a list of tool calls with arguments and a final text. It calls tools through the real ToolExecutor, so permissions, recording and validation are exercised. This is how the pipeline is tested without a model: for example, a developer script that edits a file so the check fails, then a second round that fixes it.
        Definition of done, per task
        • Behaviour works through every entry point that should have it: operations layer, tool (when agents use it), API, CLI (when listed), client (when listed).
        • Tests at the layers above, including at least one refusal case (wrong actor, wrong input, over a limit).
        • just check passes; PHPStan has no new errors.
        • New tables are in FactoryInstance::purge; new events have MessagePresenter lines; new config keys are documented in config/factory.php with a one-line comment in the existing style.
        • _notes/todo.md ticked; a lesson added to findings.md if anything surprised you.
        • Horizon restarted and the behaviour seen once for real (in the browser or CLI) before ticking a UI item. "Built and checked by tests only" is listed as such, never as done.
        Risks and open decisions
        Seven decisions are Dustin's to make; each has a default so work never waits on him. The biggest risk is unchanged from the notes: building more before the loop is proven.
        Open decisions
        Id
        Question
        Needed by
        Default if undecided
        D1
        Who may approve specs, decide change sets and approvals: owners only, or members too?
        Phase 0
        Owners only
        D2
        How does an accepted change leave the factory: local factory pull only, or also a server push of a branch to the remote?
        Phase 2
        factory pull only
        D3
        Where do checks run long term: this Mac in a working copy, a runner on the developer's machine, or a container per run?
        After Phase 3
        Working copy on this Mac, trusted projects only
        D4
        Which repository is the trial on?
        Phase 3
        This repository
        D5
        Cost ceiling per accepted item and per day
        Phase 3
        $5 per item, $20 per day
        D6
        After the trial: continue, redesign, or stop?
        End of Phase 3
        Decided by the metrics rule in the Phase 3 exit gate
        D7
        Which notification channel first: email, Slack or ntfy?
        Phase 2
        ntfy (no account, reaches a phone)
        Risks
        Risk
        Sign it is happening
        Response
        Building surface instead of proof
        Commits to the client that no gate asks for
        Hold to the non-goals; review the commit log weekly
        Model failures mistaken for design failures
        Problems that vanish on a stronger model
        Principle 2: hosted model first; Phase 4 separates them
        Criteria pass but the change is wrong
        False-pass rate above 10%
        Hidden checks in Phase 4; tighten spec.md; add review criteria
        Checks too slow or flaky in a stripped environment
        setup or test fails on an unchanged copy
        Fix the checks before the trial; a check must pass on base_commit before any run uses it
        Unattended runs leak secrets or reach the network
        Redaction hits, unexpected outbound connections
        Redaction (cross-cutting); D3 for real isolation
        Stale Horizon workers hide new behaviour
        Behaviour that matches old code
        Restart Horizon; just doctor reports worker start time against the last deploy
        Cost runs away on loops
        Daily limit hit
        Budgets in 2.7 and the daily limit
        Dustin's review time becomes the bottleneck
        Change sets waiting more than 24 hours
        Smaller work items; fewer triage drafts per night
        Appendix: where things are
        Concern
        Files
        Every write, with actor and event
        app/Operations/FactoryOperations.php, Actor.php, TeamRooms.php
        Tool registry, executor, context
        app/Tools/ToolRegistry.php, ToolExecutor.php, ToolContext.php
        Coding tools and checks
        app/Tools/Platform/Coding/*, FactoryOperations::codeRun, checks, checkRun
        Read-only workspace and working copy
        app/Workspaces/Workspace.php, WorkingCopy.php
        Starting and running work
        app/Actions/StartWorkItemRun.php, app/Jobs/ExecuteWorkflowRun.php
        Runtimes and MCP bridge
        app/Services/AgentRuntimes/*, app/Services/AgentToolServer.php, app/Console/Commands/FactoryMcp.php
        Recovery and scheduling
        app/Services/Recovery.php, CronRunner.php, routes/console.php
        Cost, usage, traces, evidence
        app/Services/Cost.php, UsageReport.php, TraceReport.php, app/Support/Evidence.php
        Presets and templates
        app/Support/AgentPresets.php, FactoryTemplates.php
        Prompts
        resources/prompts/
        Config
        config/factory.php, .env.example
        CLI
        packages/factory-cli/bin/factory
        Commands to run
        justfile
        History and lessons
        _notes/findings.md, _notes/todo.md
