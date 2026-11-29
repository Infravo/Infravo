<?php

use App\Mcp\Servers\InfravoServer;
use Laravel\Mcp\Facades\Mcp;

// Remote (HTTP, bearer token) and local (stdio: php artisan mcp:start infravo, token from INFRAVO_API_TOKEN).
Mcp::web('/mcp', InfravoServer::class)->middleware(['api.enabled', 'auth:sanctum', 'api.infravo', 'locale', 'throttle:infravo-api']);
Mcp::local('infravo', InfravoServer::class);
