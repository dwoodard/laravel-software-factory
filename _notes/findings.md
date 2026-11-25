# Findings

## Is Laravel Software Factory better than just a chat? (2026-11-11)

Short answer: not for everything. It is better for work that repeats, has to be reviewed, or has to outlast one
conversation. For a one-off question, a strong model in a plain chat is still faster and smarter.

### What it gives that a chat does not

- **G1, State outside the conversation.** Pages, work items, scheduled jobs and the activity log live in the database. The
  Inspector's report page and its work items are still there after the chat is closed, and a person or another agent can
  read them. A chat's output sits in scrollback.
- **G2, Actions with permissions and a record.** Each tool is on or off per agent and checked on the server. Every call is
  logged, which is how we could see the agent deleted page 18 twice. Batches are all or nothing, and approvals are
  available where we want them.
- **G3, The same rules for people and agents.** Dragging a page and the agent moving a page go through the same checks and
  write the same log entry (the shared operations layer).
- **G4, Grounded in the real project.** The agent reads a snapshot of committed code and names the commit. Citations are
  checked against the files. It works on any git repository.
- **G5, Not tied to one window.** The browser, the `factory` command and `/factory` in Claude Code all talk to one server. Jobs can
  run on a schedule and recover if a worker dies.
- **G6, Control over cost and privacy.** Local models by default, switchable per agent, with hosted providers optional.

### What it does not give yet

- **N1, Better answers.** The agent is a 20B local model. On 2026-11-11 it invented a "Vehicle" folder, described the wrong
  page as moved, and looped through 55 tool calls at an 8k context. The platform makes mistakes visible and reversible. It
  does not prevent them.
- **N2, Changing code.** Corrected 2026-11-25: agents can now edit files in a factory's working copy (`write_file`,
  `edit_file`) and run the checks a project owner set (`list_checks`, `run_check`), all opt-in per agent. The loop is
  still not closed: no change has left a working copy, been reviewed and been accepted (Phase 2 of the plan).
- **N3, Proof that it saves time.** Most of the platform is checked by tests and a few live runs, and many screens have not
  been seen in a browser. No real task has gone all the way through yet. This is the main risk: building infrastructure
  before showing the loop is worth it.
- **N4, Cost of running it.** It needs Horizon, Redis, MySQL, Reverb and LM Studio running, against opening a chat window.

### Where it wins and where it loses

- **Wins:** recurring or scheduled work (health checks, triage, release notes), work someone must review or audit, work
  shared across people or projects, and anything that has to stay on local models.
- **Loses:** one-off coding or thinking help.

### A test of whether it is worth it

Pick one recurring job on this repo, such as "each day, turn new commits into reviewed work items", and run it for two
weeks. Count the work items a person accepts, the time saved and the mistakes caught. If nothing gets done that would not
otherwise be done, the platform is not earning its complexity.

Open question: which recurring job should it be pointed at first?

## What broke, and why (so it does not happen again)

- **L1, Stale workers.** Horizon workers keep the code, config and container bindings they started with. A new tool, a new
  config key or a new constructor dependency fails or is missing until Horizon restarts. This hit us at least five times.
  Rules: restart Horizon after a change; make new classes work without a registration in `AppServiceProvider`; never let an
  optional feature (model loading) stop a chat.
- **L2, Tool versions are matched exactly.** `ToolExecutor::allowed()` joins on the tool's version. Bumping a version
  switches that tool off for every agent that already has it. Adding an optional parameter is not a version change.
- **L3, MySQL compares strings to integers by leading digits.** `/api/v1/factories/<uuid>` returned factory 1 because the
  UUID starts with `01`. API id parameters are now constrained to whole numbers.
- **L4, Approvals inside a transaction are rolled back with it.** A batch that needs approval would have lost the request.
  Ask for approvals before the transaction opens.
- **L5, The workspace is a snapshot of committed code.** The agent said a staged file "did not exist". Tool results now name
  the commit, and the Inspector says "not in that snapshot". Refresh with `factory workspace` after committing.
- **L6, Small local models.** At an 8k context the agent forgot what it read and looped for 50+ calls; 32k fixed it. A number in
  a prompt ("about ten tool calls") became a target. A prescribed routine hijacked unrelated requests. A placeholder name
  ("e.g. Vehicle") became a real folder. Its summaries of its own actions can be wrong, so check the database, not the
  summary. `gpt-oss-20b` through LM Studio sometimes writes a tool call the server cannot read (retried now), and hosted
  providers return "overloaded" or rate-limit errors (overload retried, rate limits not).
- **L7, Local model loading.** LM Studio's HTTP API says only loaded or not loaded. `lms load` prints a real percent, but only
  under a pseudo-terminal. Ollama reports no load progress at all. The `ModelLoader` contract handles both.
- **L8, Tests.** Keep them hermetic: a live LM Studio leaked into one test. Pint rewrites class names into imports, so string
  patches must use the imported names. Updating a model to the value it already holds in memory writes nothing. Some test
  files rely on helpers defined in other files and fail when run alone. If the whole suite prints nothing, a fatal error was
  swallowed: run the files one at a time.
- **L9, No native `confirm()` or `alert()`.** They freeze the whole page. Use `confirmAction()` and toasts.

- **L10, MySQL stops a delete that cascades through more than 30 tables (error 6575).** The count grows with the data: one
  agent was fine, a team of three with folders and handoffs was not. The test suite runs on SQLite, which has no such limit,
  so it never saw this. A factory now removes its own rows table by table before its row goes (`FactoryInstance::purge`).
  Anything new that hangs off a factory has to be added there.

- **L11, The test suite leaned on whatever was running.** With Vite running, page tests called its server-side rendering
  endpoint; with it stopped they passed. `Http::preventStrayRequests()` now fails any test that reaches a server it did not
  fake, and SSR is off in tests. A test that passes only because a dev server is up is not a test.
- **L12, SQLite hid three MySQL bugs.** An activity summary over 255 characters failed the write (now cut to fit), JSON object
  keys came back in MySQL's order, and rows with the same second came back in any order. CI now runs the suite on MySQL
  too. Compare JSON by key, and give fixtures distinct timestamps.
- **L13, Redis returns numbers as strings.** A value written with `Cache::forever($key, 123)` reads back as `"123"`, so an
  `is_int` check never passed.

- **L14, A claude-cli agent's own reads leave no record.** The Claude CLI reads with its built-in Read, Grep and Glob, which
  never pass through `ToolExecutor`. Run 206 read two files and answered correctly with zero tool calls recorded. An
  evidence criterion ("the run read this file") therefore only counts files a claude-cli agent changed, or read through
  the factory's own `read_file`.
- **L15, The lead cannot name checks it cannot see.** With `list_checks` opt-in, the lead's first `draft_spec` on work item
  237 named a check `test` that does not exist; the refusal listed the real checks and it recovered. `get_work_item` now
  lists the project's checks.

## Still open

- **O1,** Which recurring job to point the factory at for the two-week test (above).
- **O2,** The agent's page tree is still untidy (a "Vehicle" folder, an empty "Route Inspection" folder). The structure it
  wrote on the "Page Category Structure" page is Reports, Inspections, Tests.
- **O3,** A rule for the Inspector prompt: name folders from the pages' own titles, never a placeholder. Not added.
- **O4,** Context compaction is not built. Thresholds are stored but nothing acts on them.
- **O5,** Corrected 2026-11-25: coding tools and owner-set checks exist (see N2). What is missing is getting a change out:
  a run copy per run, a change set and a person's accept (Phase 2 of the plan).
- **O6,** There is no way to delete a conversation or a work item in the client. Work items and runs can go through the admin
  panel or the API.
- **O7,** Closed 2026-11-25: [AGENTS.md](../AGENTS.md) is rewritten and committed. It says tool permission is the gate and a
  project owner decides approvals.
- **O8,** `.factory/project.yaml` has a new project id from re-registering, and may be uncommitted. Items 26 and 27 and their pages
  are leftovers from test runs.
- **O9,** Not yet seen in a browser: the page tree (drag, right-click, multi-select), the picture attach and vision picker,
  the tool activity summary, the model load bar, the confirmation dialog on top of Settings.
- **O10,** `factory ask` cannot attach pictures. The API for it takes text only.

---

## Codebase health review, first run (2026-11-11)

Run with five Claude subagents (inspect recent changes, scan source, verify references, recommend, draft work item). It
did not run through the factory or the local model, so it does not yet test whether Laravel Software Factory can do this itself. No tests
were run. No work item was created: a draft exists and is waiting on a decision.

### Recommended action

- **R1, Require `update` (owner) to decide approvals.** Change `Gate::authorize('view', $factory)` to `'update'` at
  [ApprovalController.php:28](../app/Http/Controllers/Factories/ApprovalController.php#L28). Add a test that a member gets
  403 and the approval stays `pending`, a non-member gets 404, and the owner still succeeds. Follow-up: gate the
  Approve and Deny buttons at
  [SettingsDialog.vue:336-340](../resources/js/components/factory/SettingsDialog.vue#L336-L340) on `canManage`.

### Verified findings

- **F1, Any project member can decide an approval.** The gate is `view` at
  [ApprovalController.php:28](../app/Http/Controllers/Factories/ApprovalController.php#L28).
  [ProjectScopedPolicy.php:15-17](../app/Policies/ProjectScopedPolicy.php#L15-L17) gives `view` to every member, and
  `update` (lines 20-23) is owner-only. `FactoryOperations::decideApproval` checks only that the actor is human
  ([FactoryOperations.php:84-100](../app/Operations/FactoryOperations.php#L84-L100)), so the controller gate is the only check.
  The only test is owner-only ([FactorySettingsTest.php:107-121](../tests/Feature/Factories/FactorySettingsTest.php#L107-L121)).
  Open question: the policy comment says members "run", so whether members may approve is a product decision. Nothing in
  the repo says they should.
- **F2, Revoked tools are re-approved on every sync.**
  [ToolRegistry.php:61](../app/Tools/ToolRegistry.php#L61) sets `approved = true` unconditionally. It runs on every new
  factory ([FactoryInstance.php:70](../app/Models/FactoryInstance.php#L70)), `factory:tools:sync` and the seeder, and
  [ToolFrameworkTest.php:52-55](../tests/Feature/Api/ToolFrameworkTest.php#L52-L55) asserts it. Impact is limited to
  built-in tools, and only an admin can revoke.
- **F3, Cron-started runs have no human gate.** [CronRunner.php:44-45](../app/Services/CronRunner.php#L44-L45) creates a
  WorkItem from the job prompt and starts it with no user. Agents can create cron jobs
  ([FactoryOperations.php:394-410](../app/Operations/FactoryOperations.php#L394-L410)), limited only by a rate limit.
- **F4, The approval system is mostly unenforced and inconsistent.** `factory.require_approval_for`
  ([config/factory.php:32](../config/factory.php#L32)) is read nowhere, and the only `requireApproval` call is deleting a non-empty
  folder ([FactoryOperations.php:243](../app/Operations/FactoryOperations.php#L243)). The API accepts `rejected`
  ([ApprovalRequestController.php:60](../app/Http/Controllers/Api/ApprovalRequestController.php#L60)), the operations
  layer writes `denied` and `consumed`. A member can create an approval record with `status: approved` through the API
  `store` ([ApprovalRequestController.php:23-27](../app/Http/Controllers/Api/ApprovalRequestController.php#L23-L27)),
  but `requireApproval` cannot consume it today. Extends O7.
- **F5, `ApprovalRequest` serves two domains.** `factory_id` and `step_run_id` are both nullable
  ([migration:198-205](../database/migrations/2026_11_10_000001_create_factory_tables.php#L198-L205)), and
  [ApprovalController.php:22-23](../app/Http/Controllers/Factories/ApprovalController.php#L22-L23) queries both. This blurs
  Factory and StepRun.

### Status after Phase 0 (2026-11-25)

- **F1, fixed.** Deciding an approval needs `update` (owner) in the controller, Approve and Deny are hidden from members,
  and a test covers member (403, stays pending), non-member (404) and owner. Decision D1 taken as owners only.
- **F2, fixed.** A sync approves a tool only when it first registers it. A test asserts a revoked tool stays revoked.
- **F3, kept as it is.** A test shows a cron-started run can call only its agent's enabled tools. The real gate comes in
  Phase 2: nothing leaves a working copy without a person.
- **F4, fixed.** `require_approval_for`, `allow_generated_tools` and `workflow_engine_enabled` are deleted. The API creates
  an approval request only as pending, decides it only as `approved` or `denied`, and decides through
  `FactoryOperations::decideApproval`, so it is recorded and told to the agent.
- **F5, known wart.** `ApprovalRequest` still serves both factory approvals and step-run approvals. Left as it is.

### Phase 0 gate run (2026-11-25)

- Run 206, work item 234, on the dev factory's Reviewer (`claude-cli`/sonnet, read-only tools): asked who may decide an
  approval. Completed in 7 seconds with a correct answer citing `ApprovalController.php:29` and
  `FactoryOperations.php:99-110`. Started through the API, not the browser: the browser part of the gate is still open.

### Phase 1 specs drafted (2026-11-25)

1. Work item 237, "factory ask can't attach pictures...", drafted by the dev factory's lead with `factory run --draft`.
   Goal and scope right, 3 evidence and 1 review criteria, no check criteria because the project has no checks set.
   Not approved yet.



- **C1, `Workspace::read` byte limit.** The only override is a constant divided by a file count
  ([ReadFile.php:84-88](../app/Tools/Platform/Workspace/ReadFile.php#L84-L88)), not user or agent controlled.
- **C2, Workspace path confinement.** `relative()` and `confine()` reject `..`, `.git`, absolute paths and symlink
  escapes ([Workspace.php:226-265](../app/Workspaces/Workspace.php#L226-L265)).
- **C3, `lms load` from a web request.** Low severity: argv array, no shell
  ([LmStudioLoader.php:47](../app/Services/ModelLoading/LmStudioLoader.php#L47)), gated on factory `update`. Not confirmed
  whether the tests fake the loader.
- **C4, Image upload and serving.** No issue found.

### Not verified

- Whether the test suite passes. "176 tests pass" in [todo.md](todo.md) is unconfirmed.
- Whether the first approval finding is a bug or intended: needs a decision on who may approve.

### Next

- Decide who may approve (R1 or record F1 as a false positive), then create the work item.
- Rerun this review through the factory with the local model, so the result tests the premise in O1.
