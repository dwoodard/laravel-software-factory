<?php

use App\Support\AgentPresets;

return [
    'admin_emails' => array_filter(array_map('trim', explode(',', (string) env('FACTORY_ADMIN_EMAILS', 'admin@admin.com')))),
    // Off by default. On a server only one person uses, on their own machine or Tailscale network, this lets the CLI work with no token.
    // The user it acts as is the first administrator. See App\Http\Middleware\TrustedNetwork for what it will never trust.
    'trusted_network' => [
        'enabled' => (bool) env('FACTORY_TRUSTED_NETWORK', false),
        'user' => env('FACTORY_TRUSTED_USER', trim(explode(',', (string) env('FACTORY_ADMIN_EMAILS', 'admin@admin.com'))[0])),
    ],
    'agent_runtime' => env('FACTORY_AGENT_RUNTIME', 'laravel-ai'),
    'default_provider' => env('FACTORY_AI_PROVIDER', 'ollama'),
    'default_model' => env('FACTORY_AI_MODEL'),
    'default_agent' => [
        'name' => 'Lead',
        'runtime' => env('FACTORY_AGENT_RUNTIME', 'laravel-ai'),
        'provider' => env('FACTORY_AGENT_PROVIDER'),
        'model' => env('FACTORY_AGENT_MODEL'),
        'instructions' => env('FACTORY_AGENT_INSTRUCTIONS') ?: AgentPresets::general(),
    ],
    // How long one work-item run may take, in seconds. Horizon's timeout and the Redis queue's retry_after are set above it
    // (config/horizon.php, config/queue.php) so a long run is never killed early or started twice.
    'run_timeout_seconds' => (int) env('FACTORY_RUN_TIMEOUT', 1800),
    // Longer than the run timeout. A run or turn older than this with no progress is treated as interrupted.
    'stale_after_seconds' => (int) env('FACTORY_STALE_AFTER', (int) env('FACTORY_RUN_TIMEOUT', 1800) + 300),
    'requeue_pending_after_seconds' => (int) env('FACTORY_REQUEUE_PENDING_AFTER', 300),
    'default_context_window' => (int) env('FACTORY_CONTEXT_WINDOW', 32768),
    // The context window assumed for an agent on a CLI runtime (Claude, Codex), whose models hold far more than a local one.
    'cli_context_window' => (int) env('FACTORY_CLI_CONTEXT_WINDOW', 200000),
    // Tools a new factory's agent may use from the start. '*' means ToolRegistry::CORE; any other tool starts off unless a blueprint names it. List names to limit it.
    'default_tools' => ['*'],
    // Where the server keeps its read-only checkouts of registered projects. Never the live application checkout.
    'workspaces_path' => env('FACTORY_WORKSPACES_PATH', storage_path('app/factory/workspaces')),
    // How old a project's read-only copy of the code may get before the next agent turn fetches the source again, in seconds.
    // A fetch that fails (offline, source gone) keeps the old copy and is not tried again for a minute. 0 switches it off.
    'workspace_refresh_seconds' => (int) env('FACTORY_WORKSPACE_REFRESH', 300),
    // A project's named checks (setup, test) are commands its owner set. Each runs in a factory's working copy, with this many seconds at most.
    'checks' => [
        'timeout_seconds' => (int) env('FACTORY_CHECK_TIMEOUT', 600),
    ],
    // Where each factory keeps its own writable copy of the code, for the coding tools. Never the live application checkout, and never the read-only workspaces.
    'working_copies_path' => env('FACTORY_WORKING_COPIES_PATH', storage_path('app/factory/working')),
    // Flock's CLI, for the links to a checkout and each agent's worktree. Empty: found on the PATH or where Flock installs it. none: no links.
    'flock_binary' => env('FACTORY_FLOCK_BINARY', ''),
    // GitHub's CLI, for the pull requests from agent branches and for a person opening one. Empty: found on the PATH. none: no pull requests.
    'gh_binary' => env('FACTORY_GH_BINARY', ''),
    // Load a local model (LM Studio, Ollama) before the first message that needs it, and report how far it got.
    'model_loading' => [
        'enabled' => (bool) env('FACTORY_PRELOAD_MODELS', true),
        'lms' => env('LMSTUDIO_CLI', 'lms'),
        'keep_alive' => env('FACTORY_OLLAMA_KEEP_ALIVE', '30m'),
    ],
    // One-off subagents. A spawn may ask for less than these ceilings, never more. Depth is always 1.
    'subagents' => [
        'max_tool_calls' => (int) env('FACTORY_SUBAGENT_MAX_TOOL_CALLS', 8),
        'timeout_seconds' => (int) env('FACTORY_SUBAGENT_TIMEOUT', 300),
        // Local models serve one request at a time, so this stays small.
        'max_concurrent' => (int) env('FACTORY_SUBAGENT_MAX_CONCURRENT', 2),
    ],
    // Scheduled jobs start work with no person involved, each time they fire. So an agent may create only a few per hour.
    // The count is of jobs created, not jobs that exist, and people are not limited.
    'cron' => [
        'agent_creates_per_hour' => (int) env('FACTORY_CRON_AGENT_CREATES_PER_HOUR', 3),
    ],
    // A factory's team: one lead and its members.
    'team' => [
        'max_members' => (int) env('FACTORY_TEAM_MAX_MEMBERS', 8),
        // Messages agents send in team conversations, per factory. Every one can start a turn for each member it names, so this is what stops a conversation that goes in circles.
        'max_messages_per_hour' => (int) env('FACTORY_TEAM_MAX_MESSAGES', 120),
        // Switched off for the lead when its team gets its first member, so the work goes to the members. A person can switch them back on in Settings, Tools.
        'lead_gives_up' => ['list_files', 'read_file', 'search_files', 'delegate_task', 'get_subagent_run'],
        // A scheduled job the lead gets when its team gets its first member: it catches up on the team's conversations and
        // acts only on what needs it. Each run is a turn of the lead's model, so a person can slow it down or switch it off
        // in Settings, Cron, or here.
        'catch_up' => [
            'enabled' => (bool) env('FACTORY_TEAM_CATCH_UP', true),
            'name' => 'Team catch-up',
            'schedule' => env('FACTORY_TEAM_CATCH_UP_SCHEDULE', '*/10 * * * *'),
            'prompt' => 'Catch up on the team. Call team_read to see the conversations you are in and what you have not read. Act only on what needs you: answer the person, unblock a member, or ask the person with ask_person when only they can decide. Do not start new work. When nothing needs you, answer "Nothing new." and end your turn.',
        ],
    ],
    // The coding pipeline a ready work item runs: plan, implement, verify, test, review, package.
    'pipeline' => [
        // How many implement rounds a run gets. After the last one it packages what it has for a person to see.
        'max_rounds' => (int) env('FACTORY_PIPELINE_MAX_ROUNDS', 3),
        // A change set bigger than this many changed lines is still packaged, but flagged as too large to review.
        'max_diff_lines' => (int) env('FACTORY_PIPELINE_MAX_DIFF_LINES', 2000),
        // How many tool calls one agent step may make. The executor refuses the next one, so a model that loops stops.
        'max_tool_calls_per_step' => (int) env('FACTORY_PIPELINE_MAX_TOOL_CALLS', 60),
        // What one run may spend on models, in dollars, from factory.prices. Over it, the run is packaged as it stands.
        // Claude CLI usage leaves out cached input, so its cost here is a floor, not the bill.
        'max_run_cost_usd' => (float) env('FACTORY_MAX_RUN_COST', 2.00),
        // The tools each duty may use in a step, narrowed further to what the agent has switched on. bash is never offered,
        // and no step gets team, cron, settings, preference, page-delete or subagent tools. Only the planner may ask a person.
        'tools' => [
            'planner' => ['list_files', 'read_file', 'search_files', 'get_work_item', 'list_checks', 'list_pages', 'read_page', 'ask_person'],
            'developer' => ['list_files', 'read_file', 'search_files', 'get_work_item', 'list_checks', 'edit_file', 'write_file', 'run_check', 'show_diff'],
            'tester' => ['list_files', 'read_file', 'search_files', 'get_work_item', 'list_checks', 'edit_file', 'write_file', 'run_check', 'show_diff'],
            'reviewer' => ['list_files', 'read_file', 'search_files', 'get_work_item', 'list_checks', 'show_diff', 'judge_criterion'],
        ],
    ],
    // Notifications tell a project's owners when something waits for them. Each person picks a channel on their profile.
    'notifications' => [
        // How long the sign-in link in a notification works, once, in minutes.
        'link_ttl_minutes' => (int) env('FACTORY_NOTIFY_LINK_TTL', 720),
        'ntfy_server' => env('FACTORY_NTFY_SERVER', 'https://ntfy.sh'),
    ],
    // What one factory may spend on models in a day, in dollars (D5). Over it, its scheduled jobs stop until tomorrow.
    'max_daily_cost_usd' => (float) env('FACTORY_MAX_DAILY_COST', 20.00),
    // The two-week trial (plan Phase 3). Its ceilings are decision D5.
    'trial' => [
        // What one accepted change may cost on average, in dollars: the report's target.
        'cost_per_accepted_usd' => (float) env('FACTORY_TRIAL_COST_PER_ACCEPTED', 5.00),
    ],
    // How many questions one agent may have waiting for a person at once, so an agent that loops cannot flood the person.
    'decisions' => [
        'max_pending_per_agent' => (int) env('FACTORY_DECISIONS_MAX_PENDING', 5),
    ],
    // Factory-to-factory messages: how many one factory may send in an hour, so two leads cannot message each other in circles.
    'mailbox' => [
        'max_per_hour' => (int) env('FACTORY_MAILBOX_MAX_PER_HOUR', 20),
    ],
    // Collections (harnesses defined as data): how many a blueprint gives, fields each, records each, and the longest markdown field.
    'collections' => [
        'max_per_factory' => 10,
        'max_fields' => 20,
        'max_records' => (int) env('FACTORY_COLLECTION_MAX_RECORDS', 1000),
        'max_markdown' => 20000,
    ],
    // The Codex CLI runtime. It always runs read-only. Sign in once with `codex login` as the user that runs the queue worker.
    'codex' => [
        'binary' => env('FACTORY_CODEX_BINARY', 'codex'),
        'timeout_seconds' => (int) env('FACTORY_CODEX_TIMEOUT', 600),
    ],
    // The Claude Code CLI runtime. Always read-only (Read, Grep, Glob). Sign in once with `claude auth login` as the worker's user.
    'claude' => [
        'binary' => env('FACTORY_CLAUDE_BINARY', 'claude'),
        // Aliases the CLI resolves to the latest model of that size. Add a full model name here to offer a specific one.
        'models' => ['fable' => 'Fable (latest)', 'opus' => 'Opus (latest)', 'sonnet' => 'Sonnet (latest)', 'haiku' => 'Haiku (latest)'],
        'timeout_seconds' => (int) env('FACTORY_CLAUDE_TIMEOUT', 600),
    ],
    // What hosted models cost, in dollars per million tokens as [input, output], keyed by "provider/model" or by model.
    // Local models (Ollama, LM Studio) always cost nothing. A hosted model with no price here is shown as tokens, not dollars.
    // Anthropic API list prices as of 2026-11-03. The claude-cli keys are the CLI's aliases, priced as the model each resolves to.
    // On a Claude subscription the CLI is not billed per token, so for it these are what the same work would cost on the API.
    // Haiku 5.5 is this price for prompts up to 100K tokens.
    'prices' => [
        'anthropic/claude-fable-5-2' => [8.00, 40.00],
        'anthropic/claude-opus-5-5' => [4.00, 20.00],
        'anthropic/claude-sonnet-5-5' => [2.00, 10.00],
        'anthropic/claude-haiku-5-5' => [0.10, 0.50],
        'claude-cli/fable' => [8.00, 40.00],
        'claude-cli/opus' => [4.00, 20.00],
        'claude-cli/sonnet' => [2.00, 10.00],
        'claude-cli/haiku' => [0.10, 0.50],
    ],
    // The workspace's keyboard shortcuts. One list, shown in Settings and told to an agent that asks.
    'hotkeys' => [
        ['Cmd+K', 'Command palette: jump to any page, work item, conversation or setting (Ctrl+K off macOS)'],
        ['[', 'Show or hide the resources pane'],
        ['\\', 'Show or hide the focus pane'],
        [']', 'Show or hide the agent pane'],
        ['`', 'Open the agent team: switch agents or add a member. Hold it, press the arrow keys, and release to jump to that agent'],
        ['1 to 9', 'Open the Nth page'],
        ["'", 'Close the open page or work item'],
        ['/', 'Go to the message box'],
        ['Cmd+, or ,', 'Open settings (Ctrl+, off macOS). Cmd+, also works while typing'],
        ['S', 'Settings: agent (name and lane)'],
        ['I V K', 'Settings, the team: collaboration, conversations, conversation prompt'],
        ['C M P T', 'Settings, the core four: context, model, prompt, tools'],
        ['R J G L', 'Settings: cron, jobs, subagents, preferences'],
        ['A O X E U N D', 'Settings: approvals, activity, changes, traces, usage, harness, commands'],
        ['H', 'Settings: theme. Each agent has its own'],
        ['Y', 'Settings: nav bars, what sits in the top bar and each pane header'],
        ['W Q F Z', "Settings: a collection, such as Notes. Each gets its name's first letter when free, else the next of these"],
        ['← →', 'In settings: the previous or next agent on the team'],
        ['?', 'Show this list'],
        ['Esc', 'Leave the message box or close settings'],
    ],
];
