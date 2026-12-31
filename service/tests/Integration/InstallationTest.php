<?php

namespace Tests\Integration;

use App\Console\Commands\InstallSource;
use App\Context\Catalog;
use App\Query\MariaSession;
use App\Registry\Installation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use Symfony\Component\Process\Process;
use Tests\Feature\OAuthTestCase;
use Tests\RetailScenarios;
use Throwable;

final class InstallationTest extends OAuthTestCase
{
    use RetailScenarios;

    private function configure(string $mode): string
    {
        $socket = getenv('OBI_TEST_SOCKET');
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertMatchesRegularExpression('~^/tmp/obi-ci-[a-zA-Z0-9]{8}/db\.sock$~D', (string) $socket);
        $this->assertSame($socket, realpath($socket));
        $this->enableOAuth();
        $dir = $this->makeTempDir('reader');
        config(['obi.demo_enabled' => false, 'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'context.directory' => $dir, 'context.web_roots' => [$this->makeTempDir('web')],
            'installation.profile' => 'synthetic-mariadb-v1', 'installation.schema' => 'cp_sales',
            'installation.user' => 'cp_reader', 'installation.columns' => ['sales' => ['id', 'amount']],
            'installation.mode' => $mode, 'installation.socket' => $socket, 'installation.host' => '127.0.0.1',
            'installation.account_host' => $mode === 'socket' ? 'localhost' : '127.0.0.1']);
        $this->assertTrue(Installation::enabled());
        $this->createPilotUser();

        return $dir;
    }

    public function test_socket(): void
    {
        $dir = $this->configure('socket');
        $this->exercise(new PDO('mysql:unix_socket='.getenv('OBI_TEST_SOCKET'), 'root', ''), $dir);
    }

    public function test_verified_tls(): void
    {
        $this->tcp('tls_verify_identity');
    }

    public function test_mismatched_certificate(): void
    {
        $this->tcp('tls_verify_identity', true);
    }

    public function test_loopback(): void
    {
        $this->tcp('loopback');
    }

    private function tcp(string $mode, bool $mismatch = false): void
    {
        $dir = $this->configure($mode);
        $lab = $this->makeTempDir('tls');
        $name = 'obi-'.bin2hex(random_bytes(10));
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = explode(':', stream_socket_get_name($probe, false))[1];
        fclose($probe);
        config(['installation.port' => $port]);
        try {
            (new Process(['sh', __DIR__.'/tls-fixture.sh', $name, $port, $mismatch ? '127.0.0.2' : '127.0.0.1'], $lab))->mustRun();
            for ($i = 0; $i < 60; $i++) {
                try {
                    $root = new PDO("mysql:unix_socket=$lab/db.sock", 'root', '');
                    break;
                } catch (PDOException) {
                    usleep(250000);
                }
            }
            $this->assertTrue(isset($root));
            if ($mode === 'tls_verify_identity') {
                copy("$lab/other.pem", "$dir/ca.pem");
                chmod("$dir/ca.pem", 0600);
            }
            $this->exercise($root, $dir, $lab, $mismatch);
        } finally {
            unset($root);
            (new Process(['docker', 'rm', '-f', $name]))->run();
        }
    }

    private function exercise(PDO $root, string $dir, ?string $lab = null, bool $mismatch = false): void
    {
        $db = DB::connection('obi_control');
        $pass = bin2hex(random_bytes(32));
        $account = "'cp_reader'@'".config('installation.account_host')."'";
        $tls = config('installation.mode') === 'tls_verify_identity';
        $root->exec('CREATE DATABASE cp_sales');
        $root->exec("CREATE USER $account IDENTIFIED BY '$pass'".($tls ? ' REQUIRE SSL' : ''));
        $root->exec('CREATE TABLE cp_sales.sales (id INT PRIMARY KEY,amount INT NOT NULL,hidden INT) ENGINE=InnoDB');
        $root->exec('INSERT INTO cp_sales.sales VALUES '.implode(',', array_map(fn ($i) => "($i,98765,NULL)", range(1, 101))));
        $root->exec("GRANT SELECT (id,amount) ON cp_sales.sales TO $account");
        file_put_contents("$dir/reader.json", json_encode($pass));
        chmod("$dir/reader.json", 0600);
        if ($tls) {
            $this->artisan('obi:install-source')->assertFailed();
            copy("$lab/ca.pem", "$dir/ca.pem");
            chmod("$dir/ca.pem", 0600);
            if ($mismatch) {
                $this->artisan('obi:install-source')->assertFailed();
                $this->assertSame(0, $db->table('obi_sources')->count());

                return;
            }
        }
        chmod("$dir/reader.json", 0640);
        $this->artisan('obi:install-source')->assertFailed();
        chmod("$dir/reader.json", 0600);
        $this->assertSame(0, $db->table('obi_tenants')->count());
        if ($lab === null) {
            $this->artisan('obi:install-source')->assertSuccessful();
        } else {
            try {
                (new InstallSource)->registerSource(new MariaSession);
            } catch (Throwable $e) {
                $this->fail(basename($e->getFile()).' '.$e->getLine().' '.($e instanceof PDOException ? ($e->errorInfo[1] ?? 0) : $e::class));
            }
        }
        $this->artisan('obi:install-source')->assertFailed();
        $id = $db->table('obi_sources')->sole()->id;
        $this->artisan('obi:structure', ['source' => $id, 'language' => 'es', 'currency' => 'CLP', 'timezone' => 'UTC'])->assertSuccessful();
        $files = glob($dir.'/candidate-*.json');
        $this->assertCount(1, $files);
        $json = file_get_contents($files[0]);
        foreach (['hidden', '98765', 'cp_reader', $pass] as $secret) {
            $this->assertTrue(! str_contains($json, $secret));
        }
        $catalog = new Catalog;
        $version = $catalog->manage('import', $id, basename($files[0]));
        $client = $this->createStaticClient();
        $this->loginThroughForm()->assertRedirect();
        $token = $this->obtainToken($client)['access_token'];
        $this->assertSame([$id], array_column($this->tool($token, 'get_business_context')['sources'], 'id'));
        $this->assertSame('CONTEXT_STALE', $this->tool($token, 'get_business_context', ['source_id' => $id])['error']['code']);
        $catalog->manage('approve', $version);
        $catalog->manage('activate', $version);
        $context = $this->tool($token, 'get_business_context', ['source_id' => $id]);
        $this->assertSame($version, $context['context_version']);
        $args = ['source_id' => $id, 'context_version' => $version];
        $read = $args + ['sql' => 'SELECT SUM(s.amount) AS total FROM sales AS s'];
        $this->assertSame((string) (101 * 98765), $this->both($token, $read)['rows'][0][0]);
        $partial = $this->both($token, $args + ['sql' => 'SELECT s.id FROM sales AS s ORDER BY s.id ASC']);
        $this->assertSame(100, $partial['row_count']);
        $this->assertTrue($partial['truncated']);
        foreach (['DELETE FROM sales', 'SELECT s.hidden FROM sales AS s'] as $sql) {
            $this->both($token, $args + ['sql' => $sql], 422, 'SQL_DENIED');
        }
        $this->both($token, ['source_id' => (string) Str::uuid()] + $read, 403, 'FORBIDDEN');
        $root->exec("GRANT INSERT ON cp_sales.sales TO $account");
        $this->both($token, $read, 503, 'SOURCE_UNAVAILABLE');
        $root->exec("REVOKE INSERT ON cp_sales.sales FROM $account");
        $root->exec('GRANT INSERT ON cp_sales.sales TO PUBLIC');
        try {
            $this->both($token, $read, 503, 'SOURCE_UNAVAILABLE');
        } finally {
            $root->exec('REVOKE INSERT ON cp_sales.sales FROM PUBLIC');
        }
        $this->assertSame(1, $this->both($token, $read)['row_count']);
        file_put_contents("$dir/reader.json", json_encode(bin2hex(random_bytes(32))));
        $this->both($token, $read, 409, 'CONTEXT_STALE');
        $events = json_encode($db->table('obi_business_audit')->get());
        foreach ([$pass, 'SELECT', 'cp_reader', '98765'] as $secret) {
            $this->assertTrue(! str_contains($events, $secret));
        }
    }
}
