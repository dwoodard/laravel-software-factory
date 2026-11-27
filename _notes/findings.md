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

- **L16, `just dev` restarts Horizon on every file change, which kills a pipeline step in flight.** `horizon:listen` is
  what makes L1 go away while developing, but a run's step dies with the worker, and recovery only resumes the run once
  its steps have not moved for `stale_after_seconds` (35 minutes). During live runs, edit nothing, or run Horizon
  without `listen`.
- **L17, Check output carried colour codes.** Pest prints ANSI colours even under CI, so failure details reaching the
  developer and the Review view were mostly escape codes. Checks now run with `NO_COLOR` and the codes are stripped.

- **L18, An approved command is not confined to the working copy.** `bash` starts in the copy, but nothing stops a
  command from naming other paths. In factory 52 a person approved `cp index.html` into the read-only workspace (#36)
  and into the live `some-other-project` checkout (#38). The approval card first said "your checkout is not touched",
  which was false; it now warns when a command names an absolute path, `~` or `../`. Real confinement is D3 (a
  container or separate runner).

- **L19, Two blueprint bodies that say the same thing compared as different.** The seed was stored as written in code and
  every later version normalized, and MySQL returns JSON object keys in its own order (L12 again), so a change that
  changed nothing drafted a new version on MySQL only. Bodies are now normalized on the way in, including the seed, and
  compared with sorted keys.

- **L20, Two sessions running the MySQL suite share one database.** `composer test:mysql` migrates `lsf_testing` fresh,
  so a second session running it at the same time dropped tables under the first: missing tables, "table definition has
  changed" and deadlocks, all at once. Run the MySQL suite again alone before calling a failure real.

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

Drafted by the dev factory's lead (`claude-cli`/sonnet) from fuzzy requests, with `factory run "..." --draft`. The
project's checks were set first (setup, test, test-filter, lint, stan), each verified to pass on the unchanged code in
the factory's working copy. None needed rewriting by hand. Two (237, 242) first used a filter check naming an existing
test file, which passes before any change; `spec.md` now says a filter names a test that does not exist yet, and both
redrafts did. All five were approved by Dustin on 2026-11-25, which passes the Phase 1 gate.

```text
Work item 237: factory ask can't attach pictures, the API for it only takes text. let it take an image file
Spec:      draft, waiting for approval
Goal:      `factory ask` can attach a picture: the ask API accepts image files along with the message, and the CLI lets people pass an image file to send.
In scope:  app/Http/Controllers/Api/ConversationController.php, packages/factory-cli/bin/factory, tests/Feature/Api/ConversationApiTest.php
Out:       app/Services/ImageUploads.php limits and accepted types (reuse as is: PNG, JPEG, GIF, WebP, 4 pictures, 5 MB), migrations, authentication and authorization, config and dependencies, the web chat upload path (app/Http/Controllers/Factories/ConversationController.php)
Criteria:
  · 1. The full test suite passes.  [check test]
  · 2. A new test posts a valid picture as multipart images[] to the ask endpoint and gets 202, with the file stored and passed on to conversationSend.  [check test-filter test_ask_accepts_a_valid_image]
  · 3. A new test gets 422 for a non-image file, an oversized file, and more than 4 pictures, and no file is left stored.  [check test-filter test_ask_refuses_bad_images]
  · 4. A new test sends a picture with an empty message and gets 202, and a text-only JSON ask still works.  [check test-filter test_ask_with_image_and_empty_message]
  · 5. Code style (pint) passes.  [check lint]
  · 6. Static analysis (phpstan) passes.  [check stan]
  · 7. `factory ask` gains a repeatable image option (such as --image=path) that sends the file(s) as multipart, and the usage line mentions it.  [evidence packages/factory-cli/bin/factory]
  · 8. The error messages for bad pictures are clear to someone using the CLI.  [review]

Work item 240: docs/architecture still talks about setup.sh which doesnt exist anymore, clean that up
Spec:      draft, waiting for approval
Goal:      docs/architecture no longer describes setup.sh as if it exists. The Mac bootstrap section matches how setup works now (docs/setup.md and the justfile).
In scope:  docs/architecture/README.md
Out:       docs/setup.md (its note that setup.sh is gone is correct), runtimes/pi-durable/README.md, _notes/, code, config, dependencies, migrations
Criteria:
  · 1. The 'Mac bootstrap' section in docs/architecture/README.md is rewritten or removed, and it no longer presents setup.sh as a current script.  [evidence docs/architecture/README.md]
  · 2. The replacement text points to docs/setup.md and the justfile (including `just doctor`) and does not invent steps that those do not contain.  [review]
  · 3. No other content in docs/architecture/README.md is changed beyond the setup.sh references.  [review]
  · 4. The full test suite still passes.  [check test]

Work item 241: factory runs should show how long each run took
Spec:      draft, waiting for approval
Goal:      Each factory run shown in the factory's run list displays how long the run took, so people see the duration without working it out from the start and finish times.
In scope:  app/Http/Controllers/Factories/FactoryController.php, resources/js/components/factory/FactoryFocus.vue, resources/js/types/factory.ts, tests/Feature/Factories/FactoryClientTest.php
Out:       migrations, authentication and authorization, config, dependencies, how runs are executed or recorded (app/Jobs, app/Services/Recovery.php), per-step run time display, which already exists
Criteria:
  · 1. The full test suite passes.  [check test]
  · 2. A test named for run duration loads a factory page with a finished run and gets its duration (finished_at minus started_at) in the run data.  [check test-filter RunDuration]
  · 3. Code style passes.  [check lint]
  · 4. Static analysis passes.  [check stan]
  · 5. The run header in FactoryFocus.vue shows the run's duration, reusing the existing duration() formatter.  [evidence resources/js/components/factory/FactoryFocus.vue]
  · 6. A run that has not finished or never started shows no duration (or a clear 'running' label) instead of a wrong or empty value.  [review]

Work item 242: just doctor should warn me when horizon was started before my last code change
Spec:      draft, waiting for approval
Goal:      just doctor warns me when Horizon was started before my last code change, so I know its workers are running old code and need a restart. It is a warning, not a failure.
In scope:  app/Services/Doctor.php, tests/Feature/Factories/DoctorTest.php, app/Console/Commands/FactoryDoctor.php (only if the warn status needs showing differently)
Out:       migrations, authentication and authorization, config files and dependencies, the justfile recipes, how Horizon itself starts or restarts
Criteria:
  · 1. The full test suite passes.  [check test]
  · 2. A new test has Horizon started before the last code change and gets status warn with a message telling the person to restart Horizon.  [check test-filter horizon_warns_when_started_before_last_code_change]
  · 3. A new test has Horizon started after the last code change and gets status ok.  [check test-filter horizon_ok_when_started_after_last_code_change]
  · 4. A new test with an unreadable Horizon start time or code change time does not crash the check.  [check test-filter horizon_stale_check_survives_unreadable_times]
  · 5. Code style passes.  [check lint]
  · 6. Static analysis passes.  [check stan]
  · 7. The stale-Horizon check is in the Doctor horizon check and returns warn, not fail, so just doctor still exits 0 for it.  [evidence app/Services/Doctor.php]
  · 8. The warning says how long ago Horizon started, that code changed after, and to restart with just dev or just horizon.  [review]

Work item 243: link conversation messages to the runs they cause so I can see which message started a run
Spec:      draft, waiting for approval
Goal:      Each run records the conversation message that caused it, so a person can see which message started a run, and a message shows the runs it started.
In scope:  a new migration adding a nullable room_message_id to factory_workflow_runs, app/Models/WorkflowRun.php, app/Models/RoomMessage.php, app/Actions/StartWorkItemRun.php, app/Operations/TeamRooms.php, app/Http/Controllers/Api/FactoryRunController.php, app/Http/Controllers/Factories/FactorySettingsController.php
Out:       authentication and authorization, config and dependencies, existing migrations, how runs are executed (app/Jobs/ExecuteWorkflowRun.php), runs started with no message (from a work item page, cron or the API), which keep a null link
Criteria:
  · 1. The full test suite passes.  [check test]
  · 2. A test starts a run from a conversation message and finds that message on the run, finds the run on the message, and shows a run started without a message has no link.  [check test-filter RunMessageLinkTest]
  · 3. Code style passes.  [check lint]
  · 4. Static analysis passes.  [check stan]
  · 5. The run-starting code accepts the originating message and stores it on the run.  [evidence app/Actions/StartWorkItemRun.php, app/Models/WorkflowRun.php]
  · 6. The runs list shows the starting message (its author and a short excerpt) next to each run, and shows nothing when there is none.  [review]
```

### Phase 2 first live runs (2026-11-25)

The five approved specs ran through the code-change pipeline on the dev factory (`claude-cli`/sonnet for every duty),
with nobody between start and review, all at once in their own run copies.

| Work item                  | Run | Outcome                 | Time  | Steps                                                           | Change            |
| -------------------------- | --- | ----------------------- | ----- | --------------------------------------------------------------- | ----------------- |
| 240 docs: drop setup.sh    | 217 | completed               | 69 s  | prepare, plan, implement-1, test-1, verify-1, review-1, package | 1 file, +4 -3     |
| 237 `factory ask` pictures | 221 | completed               | 336 s | ... verify-1 failed, implement-2, verify-2, review-2, package   | 3 files, +134 -8  |
| 241 run duration           | 222 | completed               | 264 s | prepare to package in one round                                 | 4 files, +34 -0   |
| 242 doctor: stale Horizon  | 223 | completed               | 342 s | three rounds, sent back twice by the reviewer's must-fix        | 2 files, +131 -2  |
| 243 link messages to runs  | 224 | completed_with_failures | 284 s | one round                                                       | 10 files, +160 -8 |

- 237's first verify failed because the new tests did not exist under the names the spec gave ("No tests found"); round 2
  fixed the names and passed. This is the gate's "failed verify followed by a fix".
- 242's reviewer sent it back twice, the first time for a real bug (`ps -o lstart=` parsed as UTC).
- 243 is flagged only by the scope check: the migration, a Vue file, a types file and the new test were outside the
  spec's path-like scope. `spec.md` now asks for tests and new files' folders in scope.
- Dustin accepted 240. `factory pull 240`, run in a fresh clone of `main` (then at `b2b65ad`, newer than the run's base
  commit), applied it cleanly onto `factory/wi-240`, and all 421 tests passed there. That passes the Phase 2 gate.

### Checked and not a problem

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
