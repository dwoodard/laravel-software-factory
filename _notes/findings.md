# Findings

## Is LSF better than just a chat? (2026-11-11)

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
- **G5, Not tied to one window.** The browser, the `lsf` command and `/lsf` in Claude Code all talk to one server. Jobs can
  run on a schedule and recover if a worker dies.
- **G6, Control over cost and privacy.** Local models by default, switchable per agent, with hosted providers optional.

### What it does not give yet

- **N1, Better answers.** The agent is a 20B local model. On 2026-11-11 it invented a "Vehicle" folder, described the wrong
  page as moved, and looped through 55 tool calls at an 8k context. The platform makes mistakes visible and reversible. It
  does not prevent them.
- **N2, Changing code.** It cannot edit files or run tests, so the loop from inspect to propose to verify is not closed. Its
  output is reports and work items that a person acts on.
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
  the commit, and the Inspector says "not in that snapshot". Refresh with `lsf workspace` after committing.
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

## Still open

- **O1,** Which recurring job to point the factory at for the two-week test (above).
- **O2,** The agent's page tree is still untidy (a "Vehicle" folder, an empty "Route Inspection" folder). The structure it
  wrote on the "Page Category Structure" page is Reports, Inspections, Tests.
- **O3,** A rule for the Inspector prompt: name folders from the pages' own titles, never a placeholder. Not added.
- **O4,** Context compaction is not built. Thresholds are stored but nothing acts on them.
- **O5,** The agent cannot change code or run tests. A plan exists: named checks run in a disposable copy for trusted projects
  only, then a patch tool. Not started.
- **O6,** There is no way to delete a conversation or a work item in the client. Work items and runs can go through the admin
  panel or the API.
- **O7,** [AGENTS.md](../AGENTS.md) still says to require approval for consequential operations. It no longer matches how the
  tools work: tool permission is the gate, and only deleting a folder with content still asks.
- **O8,** `.lsf/project.yaml` has a new project id from re-registering, and may be uncommitted. Items 26 and 27 and their pages
  are leftovers from test runs.
- **O9,** Not yet seen in a browser: the page tree (drag, right-click, multi-select), the picture attach and vision picker,
  the tool activity summary, the model load bar, the confirmation dialog on top of Settings.
- **O10,** `lsf ask` cannot attach pictures. The API for it takes text only.
