# Architecture / Bootstrap foundation

## Approved boundaries

- One Laravel 13 server managing many projects and many independent factories per project.
- Durable SQL data is authoritative; Redis/Horizon executes jobs; Reverb transports live events.
- A factory has context, model, tools and prompt settings. It owns work items; runs are separate.
- Step types: CODE, AI, HUMAN, TOOL, CONTROL, WAIT. These are vocabulary only in v1.
- `AgentRuntime` is a pluggable contract; both provided implementations return `available=false`.
- No workflow scheduler, durable agent recovery, tools executor, approval API, or permissions have been implemented.
- Server-based isolated Git workspaces and /tsf Claude integrations are future phases.
- Do not run untrusted tool code or authorize merges/deployments implicitly.

## Mac bootstrap

The `setup.sh` creates a Laravel app, installs packages, scaffolds tables and CLI, and
initializes a private GitHub repository if enabled. It does not configure the MySQL
server or Redis daemon, run migrations, provision WSL2, or deploy.
