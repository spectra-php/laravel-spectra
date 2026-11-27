<?php

declare(strict_types=1);

use Laravel\Mcp\Facades\Mcp;
use Spectra\Mcp\SpectraServer;

// The MCP server over HTTP, for agents that can't start it with
// `php artisan mcp:start spectra`. Loaded only when spectra.mcp.web is on.
Mcp::web(config('spectra.mcp.web.path', 'mcp/spectra'), SpectraServer::class)
    ->middleware(config('spectra.mcp.web.middleware', ['api', 'auth:sanctum', 'throttle:60,1']));
