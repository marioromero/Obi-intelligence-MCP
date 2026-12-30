<?php

use App\Mcp\Servers\ObiServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', ObiServer::class);
