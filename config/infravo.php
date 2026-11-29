<?php

return [
    /* Set when the image is built (release version), "dev" in development. */
    'version' => env('INFRAVO_VERSION', 'dev'),

    /* Folder shared with the updater container (read status/, write requests/). Without it there is no update interface. */
    'run_path' => env('INFRAVO_RUN_PATH', '/run/infravo'),

    /* Local time for display and calendar dates ("today"). Storage stays in UTC. */
    'timezone' => env('INFRAVO_TIMEZONE', 'Europe/Berlin'),

    /* API token for the local MCP server (php artisan mcp:start infravo). */
    'mcp_token' => env('INFRAVO_API_TOKEN'),
];
