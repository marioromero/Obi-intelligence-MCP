<?php

use App\Http\Middleware\AuthenticateMcp;
use App\Http\Middleware\EnsureOAuthEnabled;
use App\Http\Middleware\NormalizeOAuthMetadata;
use App\Mcp\Servers\ObiServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Route::middleware(AuthenticateMcp::class)->group(function (): void {
    Mcp::web('/mcp', ObiServer::class);
});

// Standard Laravel MCP OAuth discovery routes, static public client only (no DCR).
Route::middleware([EnsureOAuthEnabled::class, NormalizeOAuthMetadata::class])->group(function (): void {
    Mcp::oauthRoutes(registration: false);
});
