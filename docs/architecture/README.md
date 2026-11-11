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
