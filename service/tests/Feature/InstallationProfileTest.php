<?php

namespace Tests\Feature;

use App\Registry\Installation;
use App\Registry\SourceConfig;
use Illuminate\Support\Facades\DB;
use Throwable;

final class InstallationProfileTest extends OAuthTestCase
{
    public function test_profile_is_explicit_and_fails_closed(): void
    {
        $this->enableOAuth();
        $this->assertFalse(Installation::enabled());
        $dir = $this->makeTempDir('reader');
        config(['obi.demo_enabled' => false, 'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'installation.profile' => 'synthetic-mariadb-v1', 'installation.mode' => 'tls_verify_identity',
            'installation.host' => 'db.example.test', 'context.directory' => $dir, 'context.web_roots' => [$this->makeTempDir('web')]]);
        $this->assertTrue(Installation::enabled());
        $this->assertSame('columns', config('installation.grant_mode'));
        config(['installation.grant_mode' => 'schema']);
        $this->assertFalse(Installation::enabled());
        config(['installation.profile' => 'analytics-mariadb-v2']);
        $this->assertTrue(Installation::analytics());
        foreach ([null, '', true, 'Schema', 'auto', 'columns '] as $invalid) {
            config(['installation.grant_mode' => $invalid]);
            $this->assertFalse(Installation::enabled());
        }
        config(['installation.profile' => 'synthetic-mariadb-v1', 'installation.grant_mode' => 'columns']);
        foreach (['app.debug' => true, 'obi.demo_enabled' => true, 'obi.staging.enabled' => true, 'obi.oauth.enabled' => false, 'obi.retail_pilot' => 'retail-memory-v1', 'app.url' => 'https://other.test'] as $key => $value) {
            $old = config($key);
            config([$key => $value]);
            $this->assertFalse(Installation::enabled());
            config([$key => $old]);
        }
        $source = ['code' => 'company', 'driver' => 'mariadb', 'dialect' => 'mariadb', 'endpoint_ref' => 'installation', 'credential_ref' => 'reader', 'policy' => ['version' => 1, 'allowlist' => ['sales'], 'rows' => 100, 'seconds' => 2, 'bytes' => 32768]];
        SourceConfig::check($source);
        foreach ([['loopback', 'db.example.test'], ['tls_verify_identity', 'db.example.test;port=1'], ['private_authorized', '10.1.1.1'], ['tls_verify_identity', 'localhost']] as [$mode,$host]) {
            config(['installation.mode' => $mode, 'installation.host' => $host]);
            try {
                SourceConfig::check($source);
            } catch (Throwable) {
                continue;
            }
            $this->fail('Unexpected endpoint');
        }
        config(['installation.mode' => 'socket', 'installation.socket' => '/tmp/missing.sock', 'installation.columns' => ['sales' => ['id']]]);
        $this->artisan('obi:install-source')->assertFailed();
        $this->createPilotUser();
        $this->artisan('obi:install-source')->assertFailed();
        $this->assertSame(0, DB::connection('obi_control')->table('obi_tenants')->count());
        $this->app['env'] = 'production';
        $this->assertFalse(Installation::enabled());
    }
}
