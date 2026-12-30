<?php

namespace Tests\Feature;

use App\Services\DemoSnapshotService;
use App\Support\OAuthMode;

class OAuthProductionFailClosedTest extends OAuthTestCase
{
    public function test_production_blocks_oauth_endpoints_and_demo_even_when_flags_and_credentials_exist(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $this->createStaticClient();

        $this->app['env'] = 'production';

        foreach ([
            '/.well-known/oauth-protected-resource',
            '/.well-known/oauth-protected-resource/mcp',
            '/.well-known/oauth-authorization-server',
            '/login',
            '/oauth/authorize',
        ] as $uri) {
            $this->get($uri)->assertNotFound();
        }

        $this->post('/oauth/token', ['grant_type' => 'authorization_code'])->assertNotFound();
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::LEGACY_TOKEN])->assertNotFound();
        $this->get('/storage/example.txt')->assertNotFound();
        $this->put('/storage/example.txt', ['content' => 'x'])->assertNotFound();

        $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok']);

        foreach ([$this->initializePayload(), $this->listPayload(), $this->callPayload()] as $payload) {
            $this->mcp($payload, self::LEGACY_TOKEN)
                ->assertStatus(401)
                ->assertJsonPath('error.code', 'AUTH_REQUIRED');
        }

        // Even with OAuth explicitly off, production only exposes an empty
        // fixture-free MCP surface and never the REST demo fixture.
        config(['obi.oauth.enabled' => false]);
        $list = $this->mcp($this->listPayload(), self::LEGACY_TOKEN);
        $list->assertOk();
        $this->assertSame([], $list->json('result.tools'));

        $call = $this->mcp($this->callPayload(), self::LEGACY_TOKEN);
        $call->assertStatus(400);
        $this->assertSame(-32602, $call->json('error.code'));
    }

    public function test_staging_oauth_with_insecure_session_or_missing_keys_fails_closed(): void
    {
        $this->enableOAuth();

        config(['session.secure' => false]);
        $this->assertOAuthUnavailableFailClosed();

        config([
            'session.secure' => true,
            'obi.oauth.keys_path' => sys_get_temp_dir().'/missing-keys-'.bin2hex(random_bytes(8)),
        ]);
        $this->assertOAuthUnavailableFailClosed();

        config([
            'mcp.authorization_server' => null,
            'session.secure' => true,
            'obi.oauth.keys_path' => self::$keysDir,
        ]);
        $this->getJson('/.well-known/oauth-protected-resource')->assertOk();
    }

    public function test_legacy_staging_bearer_only_works_when_oauth_is_explicitly_off(): void
    {
        $this->enableOAuth();
        config(['obi.oauth.enabled' => false]);
        $this->assertFalse(OAuthMode::requested());
        $this->assertFalse(OAuthMode::enabled());

        $this->mcp($this->initializePayload(), self::LEGACY_TOKEN)->assertOk()
            ->assertJsonPath('id', 1);
        $list = $this->mcp($this->listPayload(), self::LEGACY_TOKEN)->assertOk();
        $this->assertNotNull(collect($list->json('result.tools'))->firstWhere('name', 'demo_snapshot'));
        $call = $this->mcp($this->callPayload(), self::LEGACY_TOKEN)->assertOk();
        $this->assertSame((new DemoSnapshotService)->snapshot(), $call->json('result.structuredContent'));
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::LEGACY_TOKEN])->assertOk();

        // Explicitly requested but not ready must not downgrade to legacy bearer.
        config([
            'obi.oauth.enabled' => true,
            'obi.oauth.keys_path' => sys_get_temp_dir().'/missing-keys-'.bin2hex(random_bytes(8)),
        ]);
        $this->assertOAuthUnavailableFailClosed();
    }

    public function test_staging_requested_oauth_with_compromised_key_locations_denies_mcp(): void
    {
        $this->enableOAuth();

        $public = $this->makeTempDir('obi-public');
        $this->app->usePublicPath($public);

        $keysInPublic = $public.'/oauth-keys';
        mkdir($keysInPublic, 0700, true);

        foreach (['oauth-private.key', 'oauth-public.key'] as $key) {
            copy(self::$keysDir.'/'.$key, $keysInPublic.'/'.$key);
        }

        config(['obi.oauth.keys_path' => $keysInPublic]);
        $this->assertOAuthUnavailableFailClosed();

        $aliasDir = $this->makeTempDir('obi-key-alias');
        symlink($keysInPublic, $aliasDir.'/keys-alias');
        config(['obi.oauth.keys_path' => $aliasDir.'/keys-alias']);
        $this->assertOAuthUnavailableFailClosed();

        $privateKeys = $this->makeTempDir('obi-private-keys');
        symlink($keysInPublic.'/oauth-private.key', $privateKeys.'/oauth-private.key');
        symlink($keysInPublic.'/oauth-public.key', $privateKeys.'/oauth-public.key');
        config(['obi.oauth.keys_path' => $privateKeys]);
        $this->assertOAuthUnavailableFailClosed();
    }

    public function test_staging_requested_oauth_with_wrong_session_settings_denies_mcp(): void
    {
        $this->enableOAuth();

        config(['session.driver' => 'array']);
        $this->assertOAuthUnavailableFailClosed();
        config(['session.driver' => 'file']);

        config(['session.files' => sys_get_temp_dir().'/missing-sessions-'.bin2hex(random_bytes(8))]);
        $this->assertOAuthUnavailableFailClosed();
        config(['session.files' => $this->makeTempFile('obi-session-file', 'not-a-directory')]);
        $this->assertOAuthUnavailableFailClosed();

        $public = $this->makeTempDir('obi-public');
        $this->app->usePublicPath($public);
        $sessionsInPublic = $public.'/sessions';
        mkdir($sessionsInPublic, 0700, true);
        config(['session.files' => $sessionsInPublic]);
        $this->assertOAuthUnavailableFailClosed();

        $aliasDir = $this->makeTempDir('obi-session-alias');
        symlink($sessionsInPublic, $aliasDir.'/sessions-alias');
        config(['session.files' => $aliasDir.'/sessions-alias']);
        $this->assertOAuthUnavailableFailClosed();
    }

    public function test_staging_requested_oauth_with_invalid_control_database_denies_mcp(): void
    {
        $this->enableOAuth();

        $public = $this->makeTempDir('obi-public');
        $this->app->usePublicPath($public);
        $publicControl = $public.'/control.sqlite';
        touch($publicControl);
        config(['database.connections.obi_control.database' => $publicControl]);
        $this->assertOAuthUnavailableFailClosed();

        $private = $this->makeTempDir('obi-private');
        symlink($public, $private.'/public-link');
        config(['database.connections.obi_control.database' => $private.'/public-link/control.sqlite']);
        $this->assertOAuthUnavailableFailClosed();

        $defaultDb = $this->makeTempFile('obi-default-db', '');
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $defaultDb,
            'database.connections.obi_control.database' => $defaultDb,
        ]);
        $this->assertOAuthUnavailableFailClosed();

        $aliasDir = $this->makeTempDir('obi-db-alias');
        symlink($defaultDb, $aliasDir.'/control-link.sqlite');
        config(['database.connections.obi_control.database' => $aliasDir.'/control-link.sqlite']);
        $this->assertOAuthUnavailableFailClosed();

        config(['database.connections.obi_control.database' => $private.'/missing/control.sqlite']);
        $this->assertOAuthUnavailableFailClosed();
    }

    private function assertOAuthUnavailableFailClosed(): void
    {
        $this->assertTrue(OAuthMode::requested());
        $this->assertFalse(OAuthMode::enabled());

        foreach ([
            '/.well-known/oauth-protected-resource',
            '/.well-known/oauth-protected-resource/mcp',
            '/.well-known/oauth-authorization-server',
            '/login',
            '/oauth/authorize',
        ] as $uri) {
            $this->get($uri)->assertNotFound();
        }

        $this->post('/oauth/token', [])->assertNotFound();

        foreach ([$this->initializePayload(), $this->listPayload(), $this->callPayload()] as $payload) {
            $denied = $this->mcp($payload, self::LEGACY_TOKEN);
            $denied->assertStatus(401)->assertJsonPath('error.code', 'AUTH_REQUIRED');
            $this->assertStringContainsString(
                'resource_metadata="https://obi.test/.well-known/oauth-protected-resource/mcp"',
                (string) $denied->headers->get('WWW-Authenticate'),
            );
        }

        // The isolated REST fixture keeps its own bearer and never widens MCP.
        $this->getJson('/v1/demo')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer wrong-token'])->assertStatus(401);
        $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::LEGACY_TOKEN])
            ->assertOk()
            ->assertExactJson((new DemoSnapshotService)->snapshot());
    }
}
