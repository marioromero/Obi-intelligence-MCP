<?php

namespace Tests\Integration;

use Offline\Provision;
use PDO;
use Tests\Feature\OAuthTestCase;
use Tests\RetailScenarios;

final class RetailPilotTest extends OAuthTestCase
{
    use RetailScenarios;

    public function test_staging_retail_end_to_end_on_private_fixture(): void
    {
        $socket = getenv('OBI_TEST_SOCKET');
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertMatchesRegularExpression('~^/tmp/obi-ci-[a-zA-Z0-9]{8}/db\.sock$~D', (string) $socket);
        $this->assertSame($socket, realpath($socket));
        $this->enableOAuth();
        $this->assertTrue(app()->environment('staging'));
        $dir = $this->makeTempDir('retail');
        $root = new PDO('mysql:unix_socket='.$socket, 'root', '');
        require_once base_path('pilot/Provision.php');
        $profiles = Provision::seed($root, $dir);
        config(['obi.retail_pilot' => 'retail-v1', 'obi.retail_socket' => $socket,
            'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'registry.endpoints' => ['retail' => ['mode' => 'socket', 'path' => $socket]],
            'context.directory' => $dir, 'context.web_roots' => [$this->makeTempDir('site')],
            'readers.profiles' => $profiles]);
        $this->verifyRetail('mariadb', static function (string $shop) use ($root) {
            $root->exec("UPDATE obi_lab_$shop.items SET net_clp=7 WHERE id=1");
        });
    }
}
