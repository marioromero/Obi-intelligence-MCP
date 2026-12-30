<?php

namespace Tests\Feature;

use App\Services\DemoSnapshotService;

class OAuthFlowTest extends OAuthTestCase
{
    public function test_real_login_consent_csrf_pkce_flow_and_mcp_rest_equivalence(): void
    {
        $this->enableOAuth();
        $user = $this->createPilotUser();
        $clientId = $this->createStaticClient();

        // CSRF-protected login form.
        $this->post('/login', ['email' => self::PILOT_EMAIL, 'password' => self::PILOT_PASSWORD])
            ->assertStatus(419);

        $this->withSession(['_token' => 'csrf-login-token']);
        $beforeLoginSessionId = $this->app['session']->getId();
        $login = $this->post('/login', [
            '_token' => 'csrf-login-token',
            'email' => self::PILOT_EMAIL,
            'password' => self::PILOT_PASSWORD,
        ]);
        $login->assertStatus(302);
        $this->assertNotSame($beforeLoginSessionId, $this->app['session']->getId());
        $this->assertAuthenticatedAs($user, 'web');

        $pkce = $this->pkcePair();

        // Disallowed/unregistered redirect URI is rejected without redirecting to it.
        $badRedirect = $this->authorizeRequest($clientId, $pkce['challenge'], [
            'redirect_uri' => 'https://attacker.example.test/callback',
        ]);
        $this->assertContains($badRedirect->getStatusCode(), [400, 401]);
        $this->assertStringNotContainsString('attacker.example.test', (string) $badRedirect->headers->get('Location'));

        // PKCE plain/missing method is rejected; only S256 supported.
        $plain = $this->authorizeRequest($clientId, $pkce['challenge'], [
            'code_challenge_method' => 'plain',
        ]);
        $plain->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        // Other resource targets are rejected.
        $foreignResource = $this->authorizeRequest($clientId, $pkce['challenge'], [
            'resource' => 'https://other-resource.example.test/mcp',
        ]);
        $foreignResource->assertStatus(400)->assertJsonPath('error', 'invalid_target');

        $authorize = $this->authorizeRequest($clientId, $pkce['challenge']);
        $authorize->assertOk();
        $html = $authorize->getContent();
        $this->assertStringContainsString('OAuth Pilot Test Client', $html);
        $this->assertStringNotContainsString('@vite', $html);

        $authToken = $this->extractHidden($html, 'auth_token');
        $csrf = $this->extractHidden($html, '_token');

        // Consent approval requires CSRF.
        $this->approveConsent($clientId, $authToken)->assertStatus(419);

        $approve = $this->approveConsent($clientId, $authToken, $csrf);
        $approve->assertStatus(302);
        $location = (string) $approve->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT_URI.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame('state-123', $params['state'] ?? null);
        $code = (string) ($params['code'] ?? '');
        $this->assertNotSame('', $code);

        // Wrong PKCE verifier is rejected and does not consume the code.
        $wrongVerifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $wrong = $this->exchangeCode($clientId, $code, $wrongVerifier);
        $wrong->assertStatus(400);
        $this->assertSame('invalid_grant', $wrong->json('error'));

        $foreignTokenResource = $this->exchangeCode($clientId, $code, $pkce['verifier'], [
            'resource' => 'https://other-resource.example.test/mcp',
        ]);
        $foreignTokenResource->assertStatus(400)->assertJsonPath('error', 'invalid_target');

        $tokenResponse = $this->exchangeCode($clientId, $code, $pkce['verifier']);
        $tokenResponse->assertOk();
        $tokenJson = $tokenResponse->json();
        $token = (string) $tokenJson['access_token'];
        $this->assertSame('Bearer', $tokenJson['token_type'] ?? null);
        $this->assertGreaterThan(0, $tokenJson['expires_in'] ?? 0);
        $this->assertNotEmpty($tokenJson['refresh_token'] ?? null);

        // Authorization code replay is rejected.
        $replay = $this->exchangeCode($clientId, $code, $pkce['verifier']);
        $replay->assertStatus(400);
        $this->assertSame('invalid_grant', $replay->json('error'));

        $initialize = $this->mcp($this->initializePayload(), $token);
        $initialize->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1)
            ->assertJsonPath('result.serverInfo.name', 'OBI Intelligence MCP');

        $list = $this->mcp($this->listPayload(), $token);
        $list->assertOk();
        $tool = collect($list->json('result.tools'))->firstWhere('name', 'demo_snapshot');
        $this->assertNotNull($tool);
        $this->assertTrue($tool['annotations']['readOnlyHint'] ?? false);

        $call = $this->mcp($this->callPayload(), $token);
        $call->assertOk();
        $callJson = $call->json();
        $this->assertFalse($callJson['result']['isError'] ?? false);
        $this->assertSame((new DemoSnapshotService)->snapshot(), $callJson['result']['structuredContent']);

        // REST demo remains available only with its isolated synthetic bearer.
        $rest = $this->getJson('/v1/demo', ['Authorization' => 'Bearer '.self::LEGACY_TOKEN]);
        $rest->assertOk()->assertExactJson((new DemoSnapshotService)->snapshot());
        $this->assertSame($rest->json(), $callJson['result']['structuredContent']);

        // The old synthetic bearer is rejected on /mcp when OAuth mode is active.
        $legacyOnMcp = $this->mcp($this->listPayload(), self::LEGACY_TOKEN);
        $legacyOnMcp->assertStatus(401)->assertJsonPath('error.code', 'AUTH_REQUIRED');
        $this->assertStringContainsString(
            'resource_metadata="https://obi.test/.well-known/oauth-protected-resource/mcp"',
            (string) $legacyOnMcp->headers->get('WWW-Authenticate'),
        );

        // MCP/REST responses do not echo credentials; the token endpoint only
        // returns the issued token and never the legacy bearer or private keys.
        foreach ([$call->getContent(), $rest->getContent()] as $body) {
            $this->assertStringNotContainsString($token, $body);
            $this->assertStringNotContainsString(self::LEGACY_TOKEN, $body);
        }
        $this->assertStringNotContainsString(self::LEGACY_TOKEN, $tokenResponse->getContent());
        $this->assertStringNotContainsString('PRIVATE KEY', $tokenResponse->getContent());
    }

    public function test_guest_authorize_redirects_to_login_and_returns_to_consent(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $clientId = $this->createStaticClient();
        $pkce = $this->pkcePair();

        $guestAuthorize = $this->authorizeRequest($clientId, $pkce['challenge']);
        $guestAuthorize->assertStatus(302);
        $loginLocation = (string) $guestAuthorize->headers->get('Location');
        $this->assertStringContainsString('/login', $loginLocation);

        $csrf = (string) $this->app['session']->token();
        $login = $this->post('/login', [
            '_token' => $csrf,
            'email' => self::PILOT_EMAIL,
            'password' => self::PILOT_PASSWORD,
        ]);
        $login->assertStatus(302);

        $intended = (string) $login->headers->get('Location');
        $this->assertStringContainsString('/oauth/authorize?', $intended);
        $this->assertStringContainsString('client_id='.$clientId, $intended);

        $path = (string) parse_url($intended, PHP_URL_PATH);
        $query = (string) parse_url($intended, PHP_URL_QUERY);
        $consent = $this->get($path.'?'.$query);
        $consent->assertOk();
        $this->assertStringContainsString('OAuth Pilot Test Client', $consent->getContent());
    }

    public function test_only_authorization_code_and_refresh_grants_work_for_public_client(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $clientId = $this->createStaticClient();

        $clientCredentials = $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'scope' => 'mcp:use',
        ], ['Accept' => 'application/json']);
        $clientCredentials->assertStatus(400);
        $this->assertContains($clientCredentials->json('error'), ['invalid_client', 'unauthorized_client']);

        $passwordGrant = $this->post('/oauth/token', [
            'grant_type' => 'password',
            'client_id' => $clientId,
            'username' => self::PILOT_EMAIL,
            'password' => self::PILOT_PASSWORD,
        ], ['Accept' => 'application/json']);
        $passwordGrant->assertStatus(400);
        $this->assertSame('unsupported_grant_type', $passwordGrant->json('error'));
    }

    public function test_login_is_throttled_and_hides_hash(): void
    {
        $this->enableOAuth();
        $user = $this->createPilotUser();
        $this->assertNotSame(self::PILOT_PASSWORD, $user->getAuthPassword());
        $this->assertStringStartsWith('$2y$', $user->getAuthPassword());

        for ($i = 0; $i < 5; $i++) {
            $response = $this->withSession(['_token' => 'csrf-login-token'])
                ->post('/login', [
                    '_token' => 'csrf-login-token',
                    'email' => self::PILOT_EMAIL,
                    'password' => 'wrong-password-value-123456',
                ]);
            $response->assertStatus(302);
        }

        $blocked = $this->withSession(['_token' => 'csrf-login-token'])
            ->post('/login', [
                '_token' => 'csrf-login-token',
                'email' => self::PILOT_EMAIL,
                'password' => self::PILOT_PASSWORD,
            ]);
        $blocked->assertStatus(429);
        $this->assertAuthenticatedGuests('web');
    }

    private function assertAuthenticatedGuests(string $guard): void
    {
        $this->assertGuest($guard);
    }
}
