<?php

return [
    'admin_emails' => array_filter(array_map('trim', explode(',', (string) env('LSF_ADMIN_EMAILS', 'admin@admin.com')))),
    'agent_runtime' => env('LSF_AGENT_RUNTIME', 'laravel-ai'),
    'default_provider' => env('LSF_AI_PROVIDER', 'ollama'),
    'default_model' => env('LSF_AI_MODEL'),
    'allow_generated_tools' => false,
    'require_approval_for' => ['merge', 'deploy', 'migration', 'publish_tool'],
    'workflow_engine_enabled' => false,
];
