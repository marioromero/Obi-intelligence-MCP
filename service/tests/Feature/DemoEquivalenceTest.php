<?php

namespace Tests\Feature;

use App\Services\DemoSnapshotService;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DemoEquivalenceTest extends TestCase
{
    public function test_rest_demo_snapshot_is_deterministic_and_synthetic(): void
    {
        $first = $this->getJson('/v1/demo')->assertOk()->json();
        $second = $this->getJson('/v1/demo')->assertOk()->json();
        $expected = (new DemoSnapshotService)->snapshot();

        $this->assertSame($expected, $first);
        $this->assertSame($first, $second);
        $this->assertTrue($first['demo']);
        $this->assertSame(2, $first['item_count']);
    }

    public function test_mcp_http_initialize_tools_list_and_tools_call_match_rest(): void
    {
        $initialize = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
            ],
        ]);

        $initialize->assertOk();
        $initializeJson = $initialize->json();
        $this->assertSame('2.0', $initializeJson['jsonrpc']);
        $this->assertSame(1, $initializeJson['id']);
        $this->assertSame('2025-11-25', $initializeJson['result']['protocolVersion']);
        $this->assertArrayHasKey('tools', $initializeJson['result']['capabilities']);
        $this->assertSame('OBI Intelligence MCP', $initializeJson['result']['serverInfo']['name']);
        $this->assertSame('0.2.0', $initializeJson['result']['serverInfo']['version']);

        $list = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => (object) [],
        ]);

        $list->assertOk();
        $listJson = $list->json();
        $this->assertSame('2.0', $listJson['jsonrpc']);
        $this->assertSame(2, $listJson['id']);
        $tools = collect($listJson['result']['tools']);
        $tool = $tools->firstWhere('name', 'demo_snapshot');
        $this->assertNotNull($tool, 'demo_snapshot tool must be listed over HTTP MCP.');
        $this->assertTrue($tool['annotations']['readOnlyHint'] ?? false);
        $this->assertSame('object', $tool['inputSchema']['type'] ?? null);

        $call = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'demo_snapshot',
                'arguments' => (object) [],
            ],
        ]);

        $call->assertOk();
        $callJson = $call->json();
        $this->assertSame('2.0', $callJson['jsonrpc']);
        $this->assertSame(3, $callJson['id']);
        $this->assertArrayNotHasKey('error', $callJson);
        $this->assertFalse($callJson['result']['isError'] ?? false);
        $this->assertSame('text', $callJson['result']['content'][0]['type'] ?? null);

        $rest = $this->getJson('/v1/demo')->assertOk()->json();
        $this->assertSame($rest, $callJson['result']['structuredContent']);
        $this->assertSame($rest, json_decode($callJson['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_demo_is_disabled_in_production_even_if_flag_is_enabled(): void
    {
        $this->app['env'] = 'production';
        config(['obi.demo_enabled' => true]);

        $this->getJson('/v1/demo')->assertNotFound();

        $list = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/list',
            'params' => (object) [],
        ]);

        $list->assertOk();
        $this->assertSame([], $list->json()['result']['tools'] ?? null);

        $call = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 11,
            'method' => 'tools/call',
            'params' => [
                'name' => 'demo_snapshot',
                'arguments' => (object) [],
            ],
        ]);

        $call->assertStatus(400);
        $callJson = $call->json();
        $this->assertSame(-32602, $callJson['error']['code'] ?? null);
        $this->assertStringContainsString('not found', $callJson['error']['message'] ?? '');
    }

    public function test_demo_can_be_disabled_explicitly_in_testing(): void
    {
        config(['obi.demo_enabled' => false]);

        $this->getJson('/v1/demo')->assertNotFound();

        $list = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 20,
            'method' => 'tools/list',
            'params' => (object) [],
        ]);

        $list->assertOk();
        $this->assertSame([], $list->json()['result']['tools'] ?? null);
    }

    private function mcp(array $payload): TestResponse
    {
        return $this->postJson('/mcp', $payload, [
            'Accept' => 'application/json, text/event-stream',
        ]);
    }
}
