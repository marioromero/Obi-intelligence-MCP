<?php

use App\Http\Middleware\AuthenticateMcp;
use App\Http\Middleware\EnsureOAuthEnabled;
use App\Mcp\Servers\ObiServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Route::middleware(AuthenticateMcp::class)->group(function (): void {
    Mcp::web('/mcp', ObiServer::class);
});

// Standard Laravel MCP OAuth discovery routes, static client only (no DCR).
Route::middleware(EnsureOAuthEnabled::class)->group(function (): void {
    Mcp::oauthRoutes(registration: false);
});
