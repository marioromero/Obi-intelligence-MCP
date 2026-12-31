<?php

namespace Tests\Feature;

use App\Business\BusinessService;
use Tests\RetailScenarios;

final class MemoryPilotTest extends OAuthTestCase
{
    use RetailScenarios;

    public function test_shared_host_without_database_credentials(): void
    {
        $this->enableOAuth();
        $dir = $this->makeTempDir('retail');
        config(['obi.retail_pilot' => 'retail-memory-v1', 'obi.retail_socket' => null,
            'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'registry.endpoints' => [], 'context.directory' => $dir,
            'context.web_roots' => [$this->makeTempDir('site')], 'readers.profiles' => []]);
        $this->assertTrue(BusinessService::enabled());
        foreach (['context.web_roots' => [], 'obi.retail_socket' => '/tmp/db.sock', 'registry.endpoints' => ['retail' => []], 'readers.profiles' => ['other' => []], 'app.debug' => true, 'obi.staging.enabled' => true] as $key => $invalid) {
            $old = config($key);
            config([$key => $invalid]);
            $this->assertFalse(BusinessService::enabled());
            config([$key => $old]);
        }
        $this->verifyRetail('sqlite', function (string $shop, string $token, array $args) use ($dir) {
            foreach (['SELECT r.id, SUM(r.id) AS invalid FROM receipts AS r', 'SELECT r.id FROM receipts AS r JOIN items AS i ON r.id = i.receipt_id JOIN items AS j ON r.id = j.receipt_id', 'SELECT p.id FROM obi_principals AS p'] as $sql) {
                $this->both($token, $args + ['sql' => $sql], 422, 'SQL_DENIED');
            }
            $lock = fopen($dir, 'r');
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

            return fn () => fclose($lock);
        });
    }
}
