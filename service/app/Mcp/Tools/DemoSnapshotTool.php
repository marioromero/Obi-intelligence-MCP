<?php

namespace App\Mcp\Tools;

use App\Services\DemoSnapshotService;
use App\Support\DemoMode;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('demo_snapshot')]
#[Description('Returns a deterministic synthetic demo snapshot. Available only in local and testing environments.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class DemoSnapshotTool extends Tool
{
    public function shouldRegister(): bool
    {
        return DemoMode::enabled();
    }

    public function handle(Request $request, DemoSnapshotService $service): ResponseFactory
    {
        return Response::structured($service->snapshot());
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
