<?php

use App\Support\AgentPresets;

return [
    'admin_emails' => array_filter(array_map('trim', explode(',', (string) env('LSF_ADMIN_EMAILS', 'admin@admin.com')))),
    'agent_runtime' => env('LSF_AGENT_RUNTIME', 'laravel-ai'),
    'default_provider' => env('LSF_AI_PROVIDER', 'ollama'),
    'default_model' => env('LSF_AI_MODEL'),
    'default_agent' => [
        'name' => 'Agent',
        'runtime' => env('LSF_AGENT_RUNTIME', 'laravel-ai'),
        'provider' => env('LSF_AGENT_PROVIDER'),
        'model' => env('LSF_AGENT_MODEL'),
        'instructions' => env('LSF_AGENT_INSTRUCTIONS') ?: AgentPresets::general(),
    ],
    // Longer than the job timeout (900s). A run or turn older than this with no progress is treated as interrupted.
    'stale_after_seconds' => (int) env('LSF_STALE_AFTER', 1200),
    'requeue_pending_after_seconds' => (int) env('LSF_REQUEUE_PENDING_AFTER', 300),
    'default_context_window' => (int) env('LSF_CONTEXT_WINDOW', 8192),
    // Tools a new factory's agent may use from the start. Tools that change things are opt-in.
    'default_tools' => ['list_work_items', 'list_pages', 'read_page', 'list_cron_jobs', 'set_theme', 'get_settings', 'update_settings'],
    // Where the server keeps its read-only checkouts of registered projects. Never the live application checkout.
    'workspaces_path' => env('LSF_WORKSPACES_PATH', storage_path('app/lsf/workspaces')),
    'allow_generated_tools' => false,
    'require_approval_for' => ['merge', 'deploy', 'migration', 'publish_tool'],
    'workflow_engine_enabled' => false,
];
