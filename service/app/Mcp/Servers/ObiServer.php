<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\BusinessContextTool;
use App\Mcp\Tools\DemoSnapshotTool;
use App\Mcp\Tools\ExecuteQueryTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('OBI Intelligence MCP')]
#[Version('0.1.0')]
#[Instructions('Headless OBI Intelligence MCP scaffold. Demo tools are available only in local and testing environments.')]
final class ObiServer extends Server
{
    protected array $tools = [
        DemoSnapshotTool::class,
        BusinessContextTool::class,
        ExecuteQueryTool::class,
    ];

    protected array $resources = [];

    protected array $prompts = [];
}
