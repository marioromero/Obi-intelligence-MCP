<?php

namespace Tests\Feature;

use App\Models\PilotUser;
use DateInterval;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

abstract class OAuthTestCase extends TestCase
{
    protected const REDIRECT_URI = 'https://client.example.test/callback';

    protected const PILOT_EMAIL = 'pilot@example.test';

    protected const PILOT_PASSWORD = 'synthetic-pilot-password-0123456789';

    protected const LEGACY_TOKEN = 'synthetic-legacy-bearer-for-oauth-tests-only-0123456789abcdef';

    protected static ?string $keysDir = null;

    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$keysDir === null) {
            self::$keysDir = sys_get_temp_dir().'/obi-oauth-keys-'.bin2hex(random_bytes(8));
            mkdir(self::$keysDir, 0700, true);
            register_shutdown_function(static function (): void {
                if (self::$keysDir !== null && is_dir(self::$keysDir)) {
                    foreach (glob(self::$keysDir.'/*') ?: [] as $file) {
                        @unlink($file);
                    }
                    @rmdir(self::$keysDir);
                }
            });
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }

        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tempFiles = [];
        $this->tempDirs = [];

        Passport::$deviceCodeGrantEnabled = false;
        Passport::tokensExpireIn(new DateInterval('PT15M'));
        Passport::refreshTokensExpireIn(new DateInterval('P30D'));

        parent::tearDown();
    }

    protected function makeTempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    protected function makeTempFile(string $prefix, string $contents = ''): string
    {
        $file = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(8));
        file_put_contents($file, $contents);
        chmod($file, 0600);
        $this->tempFiles[] = $file;

        return $file;
    }

    private function removeDirectory(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }

        if (! is_dir($dir)) {
            return;
        }

        foreach (glob($dir.'/*', GLOB_MARK) ?: [] as $entry) {
            if (is_link(rtrim($entry, '/'))) {
                @unlink(rtrim($entry, '/'));

                continue;
            }

            str_ends_with($entry, '/') ? $this->removeDirectory(rtrim($entry, '/')) : @unlink($entry);
        }

        @rmdir($dir);
    }

    protected function enableOAuth(): void
    {
        $db = sys_get_temp_dir().'/obi-control-'.bin2hex(random_bytes(8)).'.sqlite';
        touch($db);
        chmod($db, 0600);
        $this->tempFiles[] = $db;

        $sessions = sys_get_temp_dir().'/obi-sessions-'.bin2hex(random_bytes(8));
        mkdir($sessions, 0700, true);
        $this->tempDirs[] = $sessions;

        $cache = sys_get_temp_dir().'/obi-cache-'.bin2hex(random_bytes(8));
        mkdir($cache, 0700, true);
        $this->tempDirs[] = $cache;

        $this->app['env'] = 'staging';

        config([
            'app.debug' => false,
            'app.url' => 'https://obi.test',
            'session.driver' => 'file',
            'session.files' => $sessions,
            'session.encrypt' => true,
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'cache.default' => 'file',
            'cache.stores.file.path' => $cache,
            'logging.default' => 'null',
            'database.default' => 'sqlite',
            'database.connections.obi_control.database' => $db,
            'passport.connection' => 'obi_control',
            'obi.demo_enabled' => true,
            'obi.staging.enabled' => true,
            'obi.staging.token_hashes' => [hash('sha256', self::LEGACY_TOKEN)],
            'obi.oauth.enabled' => true,
            'obi.oauth.issuer' => 'https://obi.test',
            'obi.oauth.redirect_uri' => self::REDIRECT_URI,
            'obi.oauth.client_name' => 'OAuth Pilot Test Client',
            'obi.oauth.keys_path' => self::$keysDir,
            'obi.oauth.access_token_ttl_minutes' => 15,
            'obi.oauth.refresh_token_ttl_days' => 30,
            'mcp.authorization_server' => 'https://obi.test',
        ]);

        URL::forceRootUrl('https://obi.test');
        URL::forceScheme('https');

        Passport::loadKeysFrom(self::$keysDir);
        Passport::tokensCan(['mcp:use' => 'Use the OBI Intelligence MCP synthetic pilot']);
        Passport::tokensExpireIn(new DateInterval('PT15M'));
        Passport::refreshTokensExpireIn(new DateInterval('P30D'));

        if (! is_file(self::$keysDir.'/oauth-private.key') || ! is_file(self::$keysDir.'/oauth-public.key')) {
            $this->artisan('passport:keys', ['--force' => true, '--length' => 2048])->assertSuccessful();
            chmod(self::$keysDir.'/oauth-private.key', 0600);
            chmod(self::$keysDir.'/oauth-public.key', 0660);
        }

        $this->artisan('obi:control-migrate')->assertSuccessful();
    }

    protected function createPilotUser(string $email = self::PILOT_EMAIL, string $password = self::PILOT_PASSWORD): PilotUser
    {
        return PilotUser::query()->create([
            'email' => strtolower($email),
            'name' => 'Synthetic Pilot',
            'password' => Hash::make($password),
            'is_active' => true,
        ]);
    }

    protected function createStaticClient(string $redirect = self::REDIRECT_URI): string
    {
        config(['obi.oauth.redirect_uri' => $redirect]);
        $this->artisan('obi:oauth-client')->assertSuccessful();

        $client = Passport::client()->newQuery()
            ->where('revoked', false)
            ->get()
            ->first(fn ($candidate): bool => $candidate->redirect_uris === [$redirect]);

        $this->assertNotNull($client, 'Static OAuth client was not created.');

        return (string) $client->getKey();
    }

    protected function loginThroughForm(string $email = self::PILOT_EMAIL, string $password = self::PILOT_PASSWORD): TestResponse
    {
        return $this->withSession(['_token' => 'csrf-login-token'])
            ->post('/login', [
                '_token' => 'csrf-login-token',
                'email' => $email,
                'password' => $password,
            ]);
    }

    /**
     * @return array{verifier: string, challenge: string}
     */
    protected function pkcePair(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return ['verifier' => $verifier, 'challenge' => $challenge];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function authorizeRequest(string $clientId, string $challenge, array $overrides = []): TestResponse
    {
        $query = array_merge([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'state-123',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => 'https://obi.test/mcp',
            'prompt' => 'consent',
        ], $overrides);

        return $this->get('/oauth/authorize?'.http_build_query($query));
    }

    protected function extractHidden(string $html, string $name): string
    {
        $pattern = '/name="'.preg_quote($name, '/').'"\s+value="([^"]*)"/';

        $this->assertSame(1, preg_match($pattern, $html, $matches), "Hidden input [$name] not found.");

        return html_entity_decode($matches[1], ENT_QUOTES);
    }

    protected function approveConsent(string $clientId, string $authToken, ?string $csrfToken = null): TestResponse
    {
        $data = [
            'state' => '',
            'client_id' => $clientId,
            'auth_token' => $authToken,
        ];

        if ($csrfToken !== null) {
            $data['_token'] = $csrfToken;
        }

        return $this->post('/oauth/authorize', $data);
    }

    protected function authorizationCode(string $clientId, string $verifier, string $challenge, string $scope = 'mcp:use'): string
    {
        $authorize = $this->authorizeRequest($clientId, $challenge, ['scope' => $scope]);
        $authorize->assertOk();

        $html = $authorize->getContent();
        $authToken = $this->extractHidden($html, 'auth_token');
        $csrf = $this->extractHidden($html, '_token');

        $approve = $this->approveConsent($clientId, $authToken, $csrf);
        $approve->assertStatus(302);

        $location = (string) $approve->headers->get('Location');
        $query = parse_url($location, PHP_URL_QUERY);
        $this->assertIsString($query);
        parse_str($query, $params);

        $this->assertSame('state-123', $params['state'] ?? null);
        $this->assertArrayHasKey('code', $params);

        return (string) $params['code'];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function exchangeCode(string $clientId, string $code, string $verifier, array $extra = []): TestResponse
    {
        return $this->post('/oauth/token', array_merge([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code' => $code,
            'code_verifier' => $verifier,
            'resource' => 'https://obi.test/mcp',
        ], $extra), ['Accept' => 'application/json']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function obtainToken(string $clientId, string $scope = 'mcp:use'): array
    {
        $pkce = $this->pkcePair();
        $code = $this->authorizationCode($clientId, $pkce['verifier'], $pkce['challenge'], $scope);

        $response = $this->exchangeCode($clientId, $code, $pkce['verifier']);
        $response->assertOk();

        /** @var array<string, mixed> $json */
        $json = $response->json();
        $this->assertSame('Bearer', $json['token_type'] ?? null);
        $this->assertIsString($json['access_token'] ?? null);
        $this->assertIsString($json['refresh_token'] ?? null);

        return $json;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function mcp(array $payload, ?string $token = null): TestResponse
    {
        $headers = ['Accept' => 'application/json, text/event-stream'];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/mcp', $payload, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    protected function initializePayload(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'phpunit-oauth', 'version' => '1.0.0'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function listPayload(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => (object) []];
    }

    /**
     * @return array<string, mixed>
     */
    protected function callPayload(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'demo_snapshot', 'arguments' => (object) []],
        ];
    }
}
