<?php

use App\Http\Middleware\AuthenticateStaging;
use App\Mcp\Servers\ObiServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Route::middleware(AuthenticateStaging::class)->group(function (): void {
    Mcp::web('/mcp', ObiServer::class);
});
