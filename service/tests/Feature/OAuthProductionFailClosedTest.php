<?php

namespace Tests\Feature;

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

        $list = $this->mcp($this->listPayload(), self::LEGACY_TOKEN);
        $list->assertOk();
        $this->assertSame([], $list->json('result.tools'));
    }

    public function test_staging_oauth_with_insecure_session_or_missing_keys_fails_closed(): void
    {
        $this->enableOAuth();

        config(['session.secure' => false]);
        $this->getJson('/.well-known/oauth-protected-resource')->assertNotFound();
        $this->get('/oauth/authorize')->assertNotFound();

        config([
            'session.secure' => true,
            'obi.oauth.keys_path' => sys_get_temp_dir().'/missing-keys-'.bin2hex(random_bytes(8)),
        ]);
        $this->getJson('/.well-known/oauth-protected-resource')->assertNotFound();
        $this->post('/oauth/token', [])->assertNotFound();

        config(['mcp.authorization_server' => null]);
        config(['session.secure' => true]);
        config(['obi.oauth.keys_path' => self::$keysDir]);
        $this->getJson('/.well-known/oauth-protected-resource')->assertOk();
    }
}
