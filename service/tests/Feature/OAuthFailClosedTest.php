<?php

namespace Tests\Feature;

use Tests\TestCase;

class OAuthFailClosedTest extends TestCase
{
    public function test_default_configuration_exposes_no_oauth_endpoints_or_storage_routes(): void
    {
        $this->assertFalse((bool) config('obi.oauth.enabled'));

        $this->getJson('/.well-known/oauth-protected-resource')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->get('/login')->assertNotFound();
        $this->post('/login', ['email' => self::class, 'password' => 'x'])->assertNotFound();
        $this->get('/oauth/authorize')->assertNotFound();
        $this->post('/oauth/authorize', [])->assertNotFound();
        $this->post('/oauth/token', [])->assertNotFound();

        $this->get('/storage/test.txt')->assertNotFound();
        $this->put('/storage/test.txt', ['content' => 'x'])->assertNotFound();
        $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }
}
