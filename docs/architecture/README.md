# Architecture / Bootstrap foundation

## Approved boundaries

- One Laravel 13 server managing many projects and many independent factories per project.
- Durable SQL data is authoritative; Redis/Horizon executes jobs; Reverb transports live events.
- A factory has context, model, tools and prompt settings. It owns work items; runs are separate.
- Step types: CODE, AI, HUMAN, TOOL, CONTROL, WAIT. These are vocabulary only in v1.
- `AgentRuntime` is a pluggable contract; both provided implementations return `available=false`.
- No workflow scheduler, durable agent recovery, tools executor, approval API, or permissions have been implemented.
- Server-based isolated Git workspaces and /lsf Claude integrations are future phases.
- Do not run untrusted tool code or authorize merges/deployments implicitly.

## Mac bootstrap

The `setup.sh` creates a Laravel app, installs packages, scaffolds tables and CLI, and
initializes a private GitHub repository if enabled. It does not configure the MySQL
server or Redis daemon, run migrations, provision WSL2, or deploy.


## What this project is

LSF is the platform that creates, configures and operates software factories for any project. It is not one factory for its own repository.
Registering this repository with `lsf init` is a development consumer of the platform, nothing more.

- **Platform:** project registration, factories, agents, conversations, work items, runs, tools, approvals, scheduling, history, clients.
- **Factory:** configuration and data on the platform (mission, agent, model, tools, context, pages, schedules). Not a copy of the app.
- **Clients:** the `lsf` CLI, `/lsf`, and the browser client. They connect to factories and hold no durable state.

Rule for every change: is this a reusable platform capability, or behavior hard-coded for one project or factory? Only the first belongs in the platform code.

## Tools

Tools are platform code (`app/Tools`), registered in `lsf_tools`, enabled per agent in `lsf_agent_tool`, and run only through `ToolExecutor`.
The executor requires the tool to be registered, approved and enabled, validates input, records every call (including refusals) in `lsf_tool_calls`, and returns errors to the model as data.
A tool receives a `ToolContext` built by the platform from the agent record. The model cannot name a factory, project or user.

## Batch tools

An agent that has to call a tool once per item is slow, loops, and repeats itself. So a tool that can sensibly act on
several things takes a list as well as a single value, with one convention:

| The tool | One | Several |
|---|---|---|
| `delete_page`, `move_page`, `read_page`, `delete_cron_job` | `id` | `ids` |
| `create_work_item`, `create_folder` | `title` | `items` |
| `write_page` | `title`, `html` | `pages` |
| `create_cron_job` | `name`, `schedule`, `prompt` | `jobs` |
| `read_file`, `list_files`, `search_files` | `path`, `pattern` | `files`, `paths`, `patterns` |

Rules every batch follows:

- **Tools that change things do all of a batch or none of it.** The batch runs in one transaction, so one bad item undoes the rest.
- **Approvals are asked for before the transaction starts.** Inside it, a refused batch would also undo the request that tells a person something is waiting.
- **Tools that only read return what they can** and report each failure on its own, so one bad path does not lose the rest.
- **A batch is capped** (50 ids, 20 items, 8 paths and so on, set in each tool's rules). A read batch shares one size budget, so many files cost no more context than one large read.
- **Adding a list is not a version change.** The executor matches the exact tool version, so bumping it would switch the tool off for every agent that already has it.
- Anything that changes the shared operations layer (`FactoryOperations`) is what a batch calls, once per item, so rules and audit entries are the same as for one.
