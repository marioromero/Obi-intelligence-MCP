<?php

namespace Tests\Feature;

class OAuthDiscoveryTest extends OAuthTestCase
{
    public function test_metadata_matches_implemented_oauth_endpoints_and_challenge_uses_https_resource_metadata(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();

        $root = $this->getJson('/.well-known/oauth-protected-resource');
        $root->assertOk()
            ->assertJsonPath('resource', 'https://obi.test')
            ->assertJsonPath('authorization_servers', ['https://obi.test'])
            ->assertJsonPath('scopes_supported', ['mcp:use']);

        $nested = $this->getJson('/.well-known/oauth-protected-resource/mcp');
        $nested->assertOk()
            ->assertJsonPath('resource', 'https://obi.test/mcp')
            ->assertJsonPath('authorization_servers', ['https://obi.test'])
            ->assertJsonPath('scopes_supported', ['mcp:use']);

        $server = $this->getJson('/.well-known/oauth-authorization-server');
        $server->assertOk()
            ->assertJsonPath('issuer', 'https://obi.test')
            ->assertJsonPath('authorization_endpoint', 'https://obi.test/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://obi.test/oauth/token')
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('scopes_supported', ['mcp:use'])
            ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token']);

        $metadata = $server->json();
        $this->assertArrayNotHasKey('registration_endpoint', $metadata);
        $this->assertArrayNotHasKey('client_id_metadata_document_supported', $metadata);
        $this->assertArrayNotHasKey('authorization_response_iss_parameter_supported', $metadata);

        $unauth = $this->mcp($this->listPayload());
        $unauth->assertStatus(401)->assertJsonPath('error.code', 'AUTH_REQUIRED');
        $challenge = (string) $unauth->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('Bearer', $challenge);
        $this->assertStringContainsString(
            'resource_metadata="https://obi.test/.well-known/oauth-protected-resource/mcp"',
            $challenge,
        );

        $this->get('/mcp')->assertStatus(401);

        // DCR, device flow, refresh-cookie and storage routes are not exposed.
        $this->postJson('/oauth/register', [])->assertNotFound();
        $this->get('/oauth/device')->assertNotFound();
        $this->post('/oauth/token/refresh')->assertNotFound();
        $this->get('/storage/example.txt')->assertNotFound();
        $this->put('/storage/example.txt', ['content' => 'x'])->assertNotFound();

        $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }
}
