<?php

namespace Tests\Feature;

use DateInterval;
use Illuminate\Support\Facades\Config;
use Laravel\Passport\Passport;

class OAuthTokenLifecycleTest extends OAuthTestCase
{
    public function test_refresh_rotation_revocation_and_mcp_scope_checks(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $clientId = $this->createStaticClient();
        $this->loginThroughForm()->assertStatus(302);

        $initial = $this->obtainToken($clientId);
        $oldAccess = (string) $initial['access_token'];
        $oldRefresh = (string) $initial['refresh_token'];

        $refresh = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $oldRefresh,
            'resource' => 'https://obi.test/mcp',
        ], ['Accept' => 'application/json']);
        $refresh->assertOk();
        $refreshed = $refresh->json();
        $newAccess = (string) ($refreshed['access_token'] ?? '');
        $newRefresh = (string) ($refreshed['refresh_token'] ?? '');
        $this->assertNotSame($oldAccess, $newAccess);
        $this->assertNotSame($oldRefresh, $newRefresh);

        $this->mcp($this->listPayload(), $newAccess)->assertOk();

        // Refresh token replay/rotation is rejected.
        $replay = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $oldRefresh,
        ], ['Accept' => 'application/json']);
        $replay->assertStatus(400);
        $this->assertSame('invalid_grant', $replay->json('error'));

        $this->artisan('obi:oauth-revoke', ['--email' => self::PILOT_EMAIL])->assertSuccessful();

        $this->mcp($this->listPayload(), $newAccess)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');

        $revokedRefresh = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $newRefresh,
        ], ['Accept' => 'application/json']);
        $revokedRefresh->assertStatus(400);
        $this->assertSame('invalid_grant', $revokedRefresh->json('error'));
    }

    public function test_token_without_mcp_use_scope_is_rejected_for_every_mcp_operation(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $clientId = $this->createStaticClient();
        $this->loginThroughForm()->assertStatus(302);

        $payload = $this->obtainToken($clientId, '');
        $token = (string) $payload['access_token'];

        foreach ([$this->initializePayload(), $this->listPayload(), $this->callPayload()] as $request) {
            $response = $this->mcp($request, $token);
            $response->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        }
    }

    public function test_expired_token_is_rejected_while_refresh_token_remains_valid(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $clientId = $this->createStaticClient();
        $this->loginThroughForm()->assertStatus(302);

        Passport::tokensExpireIn(new DateInterval('PT1S'));
        $payload = $this->obtainToken($clientId);
        $access = (string) $payload['access_token'];
        $refreshToken = (string) $payload['refresh_token'];

        $this->mcp($this->listPayload(), $access)->assertOk();
        sleep(2);

        $expired = $this->mcp($this->listPayload(), $access);
        $expired->assertStatus(401)->assertJsonPath('error.code', 'AUTH_REQUIRED');
        $this->assertNotEmpty($expired->headers->get('WWW-Authenticate'));

        $refresh = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ], ['Accept' => 'application/json']);
        $refresh->assertOk();
        $this->assertNotEmpty($refresh->json('access_token'));
    }

    public function test_inactive_user_or_revoked_client_invalidates_existing_tokens(): void
    {
        $this->enableOAuth();
        $user = $this->createPilotUser();
        $clientId = $this->createStaticClient();
        $this->loginThroughForm()->assertStatus(302);

        $payload = $this->obtainToken($clientId);
        $token = (string) $payload['access_token'];

        $this->mcp($this->listPayload(), $token)->assertOk();

        $user->forceFill(['is_active' => false])->save();
        $this->mcp($this->listPayload(), $token)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');

        $user->forceFill(['is_active' => true])->save();
        $this->mcp($this->listPayload(), $token)->assertOk();

        $client = Passport::client()->newQuery()->findOrFail($clientId);
        $client->forceFill(['revoked' => true])->save();
        $this->mcp($this->listPayload(), $token)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');
    }

    public function test_mcp_rejects_tokens_from_non_public_or_extra_grant_client_configuration(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $clientId = $this->createStaticClient();
        $this->loginThroughForm()->assertStatus(302);

        $payload = $this->obtainToken($clientId);
        $token = (string) $payload['access_token'];
        $this->mcp($this->listPayload(), $token)->assertOk();

        $client = Passport::client()->newQuery()->findOrFail($clientId);
        $client->forceFill([
            'grant_types' => ['authorization_code', 'refresh_token', 'client_credentials'],
        ])->save();

        $this->mcp($this->listPayload(), $token)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');

        $client->forceFill([
            'grant_types' => ['authorization_code', 'refresh_token'],
        ])->save();
        $this->mcp($this->listPayload(), $token)->assertOk();

        $client->forceFill(['secret' => 'synthetic-confidential-secret'])->save();

        $this->mcp($this->listPayload(), $token)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'AUTH_REQUIRED');
    }

    public function test_invalid_token_is_not_logged_or_echoed(): void
    {
        $this->enableOAuth();
        $this->createPilotUser();
        $this->createStaticClient();
        $this->loginThroughForm()->assertStatus(302);

        $logFile = sys_get_temp_dir().'/obi-oauth-log-'.bin2hex(random_bytes(8)).'.log';
        $this->tempFiles[] = $logFile;
        Config::set('logging.default', 'single');
        Config::set('logging.channels.single.path', $logFile);
        Config::set('logging.channels.single.level', 'debug');

        $marker = 'invalid-jwt-marker-do-not-log-'.bin2hex(random_bytes(8));
        $response = $this->mcp($this->listPayload(), $marker);
        $response->assertStatus(401);
        $this->assertStringNotContainsString($marker, $response->getContent());
        $this->assertStringNotContainsString(self::PILOT_PASSWORD, $response->getContent());

        $logged = is_file($logFile) ? (string) file_get_contents($logFile) : '';
        $this->assertStringNotContainsString($marker, $logged);
        $this->assertStringNotContainsString('Authorization', $logged);

        // Ephemeral keys/control DB stay outside the repository.
        $this->assertStringStartsNotWith(base_path(), self::$keysDir);
        $this->assertStringStartsNotWith(base_path(), (string) config('database.connections.obi_control.database'));
    }
}
