<?php

namespace Tests\Feature;

use App\Registry\SourceAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RegistryTest extends OAuthTestCase
{
    private function commandJson(string $action, array $data, bool $valid = true): void
    {
        $command = $this->artisan('obi:registry', ['action' => $action])
            ->expectsQuestion('Private JSON', json_encode($data, JSON_THROW_ON_ERROR))
            ->doesntExpectOutputToContain('private_marker');
        if ($valid) {
            $command->assertSuccessful();
        } else {
            $command->expectsOutput('Registry operation denied.')->assertFailed();
        }
    }

    private function register(string $type, array $data = []): string
    {
        $this->commandJson($type, $data);
        $row = DB::connection('obi_control')->table('obi_'.$type.'s')->where('active', false)->sole();
        $this->commandJson('activate', ['type' => $type, 'id' => $row->id]);

        return $row->id;
    }

    private function source(string $tenant, string $code = 'reports'): array
    {
        return ['tenant_id' => $tenant, 'code' => $code, 'driver' => 'mariadb', 'dialect' => 'mariadb',
            'endpoint_ref' => 'fixture', 'credential_ref' => 'private_marker',
            'policy' => ['version' => 1, 'allowlist' => ['totals'], 'rows' => 50, 'bytes' => 1024, 'seconds' => 2]];
    }

    private function access(string $token, ?string $id = null): array
    {
        $request = Request::create('/mcp', 'POST', ['tenant_id' => 'spoof', 'role' => 'admin', 'subject' => 2]);
        $request->headers->set('Authorization', 'Bearer '.$token);
        $request->headers->set('X-User-Id', '2');

        return app(SourceAccess::class)->visible($request, $id);
    }

    private function denied(string $token, ?string $id = null): void
    {
        try {
            $this->access($token, $id);
            $this->fail('Expected rejection');
        } catch (AuthorizationException $e) {
            $this->assertSame('FORBIDDEN', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_real_pkce_identity_isolation_selection_and_revocation(): void
    {
        $this->enableOAuth();
        config(['registry.endpoints' => ['fixture' => ['mode' => 'loopback', 'host' => '127.0.0.1', 'port' => 3306]]]);
        $user = $this->createPilotUser();
        $other = $this->createPilotUser('other@example.test');
        $client = $this->createStaticClient();
        $this->loginThroughForm()->assertRedirect();
        $token = $this->obtainToken($client)['access_token'];
        $this->denied($token);
        $p = $this->register('principal', ['subject' => $user->id]);
        $q = $this->register('principal', ['subject' => $other->id]);
        $a = $this->register('tenant');
        $b = $this->register('tenant');
        $this->denied($token);
        $m = $this->register('membership', ['principal_id' => $p, 'tenant_id' => $a, 'role' => 'reader']);
        $this->register('membership', ['principal_id' => $q, 'tenant_id' => $b, 'role' => 'reader']);
        $one = $this->register('source', $this->source($a));
        $two = $this->register('source', $this->source($b));
        $third = $this->register('source', $this->source($a, 'summary'));
        $this->assertSame([$one, $third], array_column($this->access($token), 'id'));
        $this->assertSame([['id' => $one, 'code' => 'reports', 'dialect' => 'mariadb']], $this->access($token, $one));
        $this->denied($token, $two);
        $this->denied($token, 'missing');
        $this->denied(self::LEGACY_TOKEN);
        $this->denied('invalid.jwt.fixture');
        $this->denied($this->obtainToken($client, '')['access_token']);
        $this->commandJson('select', ['principal_id' => $p, 'tenant_id' => $b], false);
        foreach (['source' => $one, 'tenant' => $a, 'membership' => $m, 'principal' => $p] as $type => $id) {
            $this->commandJson('revoke', compact('type', 'id'));
            $this->denied($token, $one);
            $this->commandJson('activate', compact('type', 'id'));
            $this->assertSame($one, $this->access($token, $one)[0]['id']);
        }
        $link = ['principal_id' => $p, 'tenant_id' => $b];
        $second = $this->register('membership', $link + ['role' => 'reader']);
        $this->denied($token);
        $this->commandJson('select', $link);
        $this->assertSame([$two], array_column($this->access($token), 'id'));
        $this->denied($token, $one);
        $this->commandJson('revoke', ['type' => 'membership', 'id' => $second]);
        $this->denied($token);
        $this->commandJson('select', $link, false);
        $this->commandJson('select', ['principal_id' => $p, 'tenant_id' => $a]);
        $this->assertCount(2, $this->access($token));
        $this->app['auth']->guard('web')->logout();
        $this->loginThroughForm('other@example.test')->assertRedirect();
        $otherToken = $this->obtainToken($client)['access_token'];
        $this->assertSame([$two], array_column($this->access($otherToken), 'id'));
        $this->denied($otherToken, $one);
        config(['obi.oauth.issuer' => 'https://changed.example.test']);
        $this->denied($otherToken, $two);
        config(['obi.oauth.issuer' => 'https://obi.test']);
        $this->assertCount(1, $this->access($otherToken));
        config(['registry.endpoints' => []]);
        $this->denied($otherToken, $two);
        config(['obi.oauth.enabled' => false]);
        $this->denied(self::LEGACY_TOKEN);
    }

    public function test_private_config_and_reversible_control_schema(): void
    {
        $this->enableOAuth();
        $this->commandJson('principal', ['subject' => 9999], false);
        $this->commandJson('tenant', ['tenant_id' => 'spoof'], false);
        $tenant = $this->register('tenant');
        $data = $this->source($tenant);
        $tcp = ['mode' => 'loopback', 'host' => '127.0.0.1', 'port' => 3306];
        foreach ([
            $tcp, ['mode' => 'socket', 'path' => '/run/mysql/mysql.sock'],
            ['mode' => 'tls_verify_identity', 'host' => 'db.example.test', 'port' => 3306],
            ['mode' => 'private_authorized', 'host' => '10.1.2.3', 'port' => 3306],
        ] as $index => $endpoint) {
            config(['registry.endpoints' => ['fixture' => $endpoint]]);
            $this->register('source', $this->source($tenant, 'fixture_'.$index));
        }
        foreach ([
            [], ['mode' => 'socket', 'path' => '/../x.sock'], ['mode' => 'private_authorized', 'host' => '169.254.169.254', 'port' => 3306],
            ['mode' => 'tls_verify_identity', 'host' => 'localhost', 'port' => 3306],
            ['mode' => 'tcp', 'host' => 'db.example.test', 'port' => 3306],
            ['port' => 65536] + $tcp, ['host' => 'example.test'] + $tcp, ['password' => 'private_marker'] + $tcp,
        ] as $endpoint) {
            config(['registry.endpoints' => ['fixture' => $endpoint]]);
            $this->commandJson('source', $data, false);
        }
        config(['registry.endpoints' => ['fixture' => $tcp]]);
        foreach ([['driver' => 'unknown'], ['policy' => ['rows' => 0] + $data['policy']], ['policy' => ['allowlist' => ['*']] + $data['policy']], ['password' => 'private_marker'], ['credential_ref' => 'https://example.test']] as $bad) {
            $this->commandJson('source', $bad + $data, false);
        }
        $this->assertSame(4, DB::connection('obi_control')->table('obi_sources')->count());
        config(['database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->assertFalse(Schema::connection('sqlite')->hasTable('obi_sources'));
        $migration = require database_path('control-migrations/2026_12_31_000001_create_registry.php');
        $migration->down();
        $this->assertFalse(Schema::connection('obi_control')->hasTable('obi_sources'));
        $this->assertTrue(Schema::connection('obi_control')->hasTable('obi_pilot_users'));
        $migration->up();
        $this->assertSame(0, DB::connection('obi_control')->table('obi_tenants')->count());
    }
}
