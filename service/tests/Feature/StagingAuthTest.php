<?php

namespace Tests\Feature;

use App\Services\DemoSnapshotService;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StagingAuthTest extends TestCase
{
    private const TOKEN = 'synthetic-staging-token-for-tests-only-7f3a9c1e5b2d4f60';

    private const NEW_TOKEN = 'synthetic-rotated-staging-token-for-tests-only-0a1b2c3d4e5f6071';

    private function useStaging(bool $enabled = true, array $hashes = [], bool $demoEnabled = true): void
    {
        $this->app['env'] = 'staging';
        config([
            'app.debug' => false,
            'obi.demo_enabled' => $demoEnabled,
            'obi.staging.enabled' => $enabled,
            'obi.staging.token_hashes' => $hashes,
        ]);
    }

    /**
     * @return list<string>
     */
    private function hashToken(string $token): array
    {
        return [hash('sha256', $token)];
    }

    public function test_staging_requires_valid_bearer_for_rest_and_mcp(): void
    {
        $this->useStaging(true, $this->hashToken(self::TOKEN));

        $this->getJson('/v1/demo')->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer wrong-token'])->assertStatus(401);
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()
            ->assertExactJson((new DemoSnapshotService)->snapshot());

        $initialize = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
            ],
        ];
        $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => (object) []];
        $call = [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'demo_snapshot', 'arguments' => (object) []],
        ];

        foreach ([$initialize, $list, $call] as $payload) {
            $this->mcp($payload)->assertStatus(401)
                ->assertJsonPath('error.code', 'AUTH_REQUIRED');
            $this->mcp($payload, 'wrong-token')->assertStatus(401);
        }

        $this->get('/mcp')->assertStatus(401);
        $this->get('/mcp', ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(405);

        $this->mcp($initialize, self::TOKEN)->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1);

        $tools = $this->mcp($list, self::TOKEN)->assertOk()->json('result.tools');
        $this->assertNotNull(collect($tools)->firstWhere('name', 'demo_snapshot'));

        $callJson = $this->mcp($call, self::TOKEN)->assertOk()->json();
        $rest = $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertOk()->json();
        $this->assertSame($rest, $callJson['result']['structuredContent']);
        $this->assertSame($rest, json_decode($callJson['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_staging_defaults_fail_closed_without_opt_in_or_token_hash(): void
    {
        $this->assertFalse((bool) config('obi.staging.enabled'));
        $this->assertSame([], config('obi.staging.token_hashes'));

        $this->app['env'] = 'staging';

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');

        $initialize = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
            ],
        ];

        $this->mcp($initialize, self::TOKEN)->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');
    }

    public function test_staging_disabled_or_unconfigured_fails_closed(): void
    {
        $this->useStaging(false, $this->hashToken(self::TOKEN));

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(401);
        $this->mcp($this->listPayload(), self::TOKEN)->assertStatus(401);

        $this->useStaging(true, []);

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(401);
        $this->mcp($this->listPayload(), self::TOKEN)->assertStatus(401);

        $this->useStaging(true, ['not-a-sha256-digest']);

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(401);
        $this->mcp($this->listPayload(), self::TOKEN)->assertStatus(401);
    }

    public function test_staging_token_can_be_rotated_and_revoked(): void
    {
        $this->useStaging(true, array_merge($this->hashToken(self::TOKEN), $this->hashToken(self::NEW_TOKEN)));

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertOk();
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::NEW_TOKEN])->assertOk();

        // Revoke the old token while keeping the rotated token active.
        $this->useStaging(true, $this->hashToken(self::NEW_TOKEN));

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(401);
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::NEW_TOKEN])->assertOk();
        $this->mcp($this->listPayload(), self::TOKEN)->assertStatus(401);
        $this->mcp($this->listPayload(), self::NEW_TOKEN)->assertOk();

        // Revoke all credentials, and disable staging explicitly.
        $this->useStaging(true, []);
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::NEW_TOKEN])->assertStatus(401);

        $this->useStaging(false, $this->hashToken(self::NEW_TOKEN));
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::NEW_TOKEN])->assertStatus(401);
    }

    public function test_staging_demo_flag_disables_fixtures_even_with_valid_token(): void
    {
        $this->useStaging(true, $this->hashToken(self::TOKEN), demoEnabled: false);

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertNotFound();

        $list = $this->mcp($this->listPayload(), self::TOKEN)->assertOk();
        $this->assertSame([], $list->json('result.tools'));

        $call = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => 'demo_snapshot', 'arguments' => (object) []],
        ], self::TOKEN)->assertStatus(400);
        $this->assertSame(-32602, $call->json('error.code'));
    }

    public function test_production_stays_blocked_with_staging_flag_and_valid_token(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.debug' => false,
            'obi.demo_enabled' => true,
            'obi.staging.enabled' => true,
            'obi.staging.token_hashes' => $this->hashToken(self::TOKEN),
        ]);

        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::TOKEN])->assertNotFound();

        $list = $this->mcp($this->listPayload(), self::TOKEN)->assertOk();
        $this->assertSame([], $list->json('result.tools'));

        $call = $this->mcp([
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => ['name' => 'demo_snapshot', 'arguments' => (object) []],
        ], self::TOKEN)->assertStatus(400);
        $this->assertSame(-32602, $call->json('error.code'));
    }

    public function test_health_is_public_and_minimal_in_staging_without_auth(): void
    {
        $this->useStaging(true, $this->hashToken(self::TOKEN));

        $response = $this->getJson('/health');

        $response->assertOk();
        $response->assertExactJson(['status' => 'ok']);
        $this->assertNull($response->headers->get('WWW-Authenticate'));
        $this->assertStringNotContainsString('staging', $response->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
    }

    public function test_staging_configuration_is_serializable_for_laravel_config_cache(): void
    {
        $hash = hash('sha256', self::TOKEN);
        $keys = ['OBI_STAGING_ENABLED', 'OBI_STAGING_TOKEN_HASHES', 'OBI_DEMO_ENABLED'];
        $previous = [];

        foreach ($keys as $key) {
            $previous[$key] = [
                getenv($key),
                $_ENV[$key] ?? null,
                $_SERVER[$key] ?? null,
            ];
        }

        putenv('OBI_STAGING_ENABLED=true');
        putenv('OBI_STAGING_TOKEN_HASHES='.$hash);
        putenv('OBI_DEMO_ENABLED=true');
        $_ENV['OBI_STAGING_ENABLED'] = $_SERVER['OBI_STAGING_ENABLED'] = 'true';
        $_ENV['OBI_STAGING_TOKEN_HASHES'] = $_SERVER['OBI_STAGING_TOKEN_HASHES'] = $hash;
        $_ENV['OBI_DEMO_ENABLED'] = $_SERVER['OBI_DEMO_ENABLED'] = 'true';

        try {
            $this->artisan('config:cache')->assertSuccessful();

            $cached = require base_path('bootstrap/cache/config.php');
            $this->assertSame(true, $cached['obi']['staging']['enabled']);
            $this->assertSame([$hash], $cached['obi']['staging']['token_hashes']);
            $this->assertArrayNotHasKey('OBI_STAGING_TOKEN_HASHES', $cached);
        } finally {
            $this->artisan('config:clear')->assertSuccessful();

            foreach ($previous as $key => [$env, $envArray, $serverArray]) {
                if ($env === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$env);
                }

                if ($envArray === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $envArray;
                }

                if ($serverArray === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $serverArray;
                }
            }
        }
    }

    private function listPayload(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => (object) [],
        ];
    }

    private function mcp(array $payload, ?string $token = null): TestResponse
    {
        $headers = ['Accept' => 'application/json, text/event-stream'];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/mcp', $payload, $headers);
    }
}
