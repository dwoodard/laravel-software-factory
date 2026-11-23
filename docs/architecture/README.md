# Architecture / Bootstrap foundation

## Approved boundaries

- One Laravel 13 server managing many projects and many independent factories per project.
- Durable SQL data is authoritative; Redis/Horizon executes jobs; Reverb transports live events.
- A factory has context, model, tools and prompt settings. It owns work items; runs are separate.
- Step types: CODE, AI, HUMAN, TOOL, CONTROL, WAIT. These are vocabulary only in v1.
- `AgentRuntime` is a pluggable contract; both provided implementations return `available=false`.
- No workflow scheduler, durable agent recovery, tools executor, approval API, or permissions have been implemented.
- Server-based isolated Git workspaces and /factory Claude integrations are future phases.
- Do not run untrusted tool code or authorize merges/deployments implicitly.

## Mac bootstrap

The `setup.sh` creates a Laravel app, installs packages, scaffolds tables and CLI, and
initializes a private GitHub repository if enabled. It does not configure the MySQL
server or Redis daemon, run migrations, provision WSL2, or deploy.

## What this project is

Laravel Software Factory is the platform that creates, configures and operates software factories for any project. It is not one factory for its own repository.
Registering this repository with `factory init` is a development consumer of the platform, nothing more.

- **Platform:** project registration, factories, agents, conversations, work items, runs, tools, approvals, scheduling, history, clients.
- **Factory:** configuration and data on the platform (mission, agent, model, tools, context, pages, schedules). Not a copy of the app.
- **Clients:** the `factory` CLI, `/factory`, and the browser client. They connect to factories and hold no durable state.

Rule for every change: is this a reusable platform capability, or behavior hard-coded for one project or factory? Only the first belongs in the platform code.

## Tools

Tools are platform code (`app/Tools`), registered in `factory_tools`, enabled per agent in `factory_agent_tool`, and run only through `ToolExecutor`.
The executor requires the tool to be registered, approved and enabled, validates input, records every call (including refusals) in `factory_tool_calls`, and returns errors to the model as data.
A tool receives a `ToolContext` built by the platform from the agent record. The model cannot name a factory, project or user.

## Batch tools

An agent that has to call a tool once per item is slow, loops, and repeats itself. So a tool that can sensibly act on
several things takes a list as well as a single value, with one convention:

| The tool                                                   | One                          | Several                      |
| ---------------------------------------------------------- | ---------------------------- | ---------------------------- |
| `delete_page`, `move_page`, `read_page`, `delete_cron_job` | `id`                         | `ids`                        |
| `create_work_item`, `create_folder`                        | `title`                      | `items`                      |
| `write_page`                                               | `title`, `html`              | `pages`                      |
| `create_cron_job`                                          | `name`, `schedule`, `prompt` | `jobs`                       |
| `read_file`, `list_files`, `search_files`                  | `path`, `pattern`            | `files`, `paths`, `patterns` |

Rules every batch follows:

- **Tools that change things do all of a batch or none of it.** The batch runs in one transaction, so one bad item undoes the rest.
- **Approvals are asked for before the transaction starts.** Inside it, a refused batch would also undo the request that tells a person something is waiting.
- **Tools that only read return what they can** and report each failure on its own, so one bad path does not lose the rest.
- **A batch is capped** (50 ids, 20 items, 8 paths and so on, set in each tool's rules). A read batch shares one size budget, so many files cost no more context than one large read.
- **Adding a list is not a version change.** The executor matches the exact tool version, so bumping it would switch the tool off for every agent that already has it.
- Anything that changes the shared operations layer (`FactoryOperations`) is what a batch calls, once per item, so rules and audit entries are the same as for one.

## Loading local models

A local provider (LM Studio, Ollama) loads a model the first time it is asked for, and the person waits with nothing to
look at. The platform loads it first, through a contract, and shows how far it got.

- **The contract is `App\Contracts\ModelLoader`.** A loader says which providers it handles, whether a model is loaded
  now (`true`, `false`, or `null` when that cannot be told), and how to load one, calling a callback with a percent only
  when the provider really reports one. A provider with nothing to load, such as a hosted one, has no loader.
- **`ModelLoaders` is the only thing that uses it.** It loads before a turn when a model is clearly not loaded, one load at a
  time per model, and keeps progress in `LoadState` (the cache). If a load fails the turn goes on, and the provider loads
  the model itself as it always did.
- **Loaders today:** `LmStudioLoader` runs the `lms load` command under a pseudo-terminal and reads the percent it prints.
  `OllamaLoader` makes one call that returns when the model is ready. Ollama reports no progress, so the coordinator
  remembers how long each load took, and screens show that as an estimate.
- **To support another provider,** implement `ModelLoader` and add it to the `factory.model-loaders` tag in
  `AppServiceProvider`. Nothing else changes: the Agent pane and the Model tab read the same `LoadState`.
- **Safety:** a loader runs a fixed action. The model name must be a plain id, must be one the provider itself lists, and is
  never an option or a path. Starting a load from the Model tab is for project owners.
- **Setting:** `FACTORY_PRELOAD_MODELS=false` turns this off. `LMSTUDIO_CLI` is the path to `lms` if it is not on the workers' PATH.
