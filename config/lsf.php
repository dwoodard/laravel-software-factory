<?php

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
        'instructions' => env('LSF_AGENT_INSTRUCTIONS', 'You are the agent of a software factory. Help the developer understand and improve the project. Be concise and say when you are unsure.'),
    ],
    'allow_generated_tools' => false,
    'require_approval_for' => ['merge', 'deploy', 'migration', 'publish_tool'],
    'workflow_engine_enabled' => false,
];
