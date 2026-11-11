<?php

return [
    'agent_runtime' => env('LSF_AGENT_RUNTIME', 'laravel-ai'),
    'allow_generated_tools' => false,
    'require_approval_for' => ['merge', 'deploy', 'migration', 'publish_tool'],
    'workflow_engine_enabled' => false,
];
