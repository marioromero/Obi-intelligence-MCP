<?php

namespace Tests\Integration;

use App\Context\Catalog;
use App\Pilot\Retail;
use App\Support\OAuthMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Tests\Feature\OAuthTestCase;
use Tests\RetailScenarios;

final class AnalyticsFlowTest extends OAuthTestCase
{
    use RetailScenarios;

    public function test_authenticated_context_and_all_detail_pages_across_transports(): void
    {
        $socket = getenv('OBI_TEST_SOCKET');
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertMatchesRegularExpression('~^/tmp/obi-ci-[a-zA-Z0-9]{8}/db\.sock$~D', (string) $socket);
        $this->assertSame($socket, realpath($socket));
        $root = new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4', 'root', '');
        $this->assertSame(1, (int) $root->query('SELECT @@skip_networking')->fetchColumn());
        $this->enableOAuth();
        $user = $this->createPilotUser();
        $db = DB::connection('obi_control');
        $principal = (string) Str::uuid();
        $old = (string) Str::uuid();
        $db->table('obi_tenants')->insert(['id' => $old, 'active' => true]);
        $db->table('obi_principals')->insert(['id' => $principal, 'subject' => $user->getKey(), 'active' => true, 'issuer' => OAuthMode::issuer(), 'selected_tenant' => $old]);
        $db->table('obi_memberships')->insert(['id' => (string) Str::uuid(), 'principal_id' => $principal, 'tenant_id' => $old, 'active' => true, 'role' => 'reader']);
        $dir = $this->makeTempDir('reader');
        $pass = bin2hex(random_bytes(32));
        file_put_contents("$dir/reader.json", json_encode($pass));
        chmod("$dir/reader.json", 0600);
        config(['obi.demo_enabled' => false, 'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'context.directory' => $dir, 'context.web_roots' => [$this->makeTempDir('web')],
            'installation.profile' => 'analytics-mariadb-v2', 'installation.schema' => 'obi_flow',
            'installation.user' => 'obi_flow_reader', 'installation.mode' => 'socket', 'installation.socket' => $socket,
            'installation.account_host' => 'localhost', 'installation.columns' => ['obi_flow.v_samples' => ['id', 'label', 'point']],
            'analytics.rows' => 101, 'analytics.bytes' => 131072, 'analytics.principal' => $principal]);
        $previous = (string) Str::uuid();
        $db->table('obi_sources')->insert(['id' => $previous, 'tenant_id' => $old, 'code' => 'prior', 'driver' => 'retail_memory', 'dialect' => 'sqlite', 'endpoint_ref' => 'memory', 'credential_ref' => 'none', 'policy' => json_encode(Retail::POLICY), 'active' => true]);
        $root->exec('CREATE DATABASE obi_flow CHARACTER SET utf8mb4');
        $root->exec("CREATE USER 'obi_flow_reader'@'localhost' IDENTIFIED BY '$pass'");
        try {
            $root->exec('CREATE TABLE obi_flow.samples (id INT PRIMARY KEY, label VARCHAR(100),point DECIMAL(10,2), password VARCHAR(60))');
            $values = array_map(static fn (int $n) => "($n,'Señal ágil',NULLIF($n,202),'hidden-value')", range(1, 207));
            $root->exec('INSERT INTO obi_flow.samples VALUES '.implode(',', $values));
            $root->exec('CREATE SQL SECURITY DEFINER VIEW obi_flow.v_samples AS SELECT * FROM obi_flow.samples');
            $root->exec("GRANT SELECT(id,label,point) ON obi_flow.v_samples TO 'obi_flow_reader'@'localhost'");
            $client = $this->createStaticClient();
            $this->loginThroughForm()->assertRedirect();
            $token = $this->obtainToken($client)['access_token'];
            $this->artisan('obi:install-source')->assertSuccessful();
            $this->artisan('obi:install-source')->assertFailed();
            $this->assertSame(1, $db->table('obi_principals')->count());
            $this->assertNotSame($old, $db->table('obi_principals')->sole()->selected_tenant);
            $id = $db->table('obi_sources')->where('endpoint_ref', 'installation')->sole()->id;
            $this->assertSame(1, $db->table('obi_memberships')->where('tenant_id', $old)->sole()->active);
            $this->assertSame(1, $db->table('obi_sources')->where('id', $previous)->sole()->active);
            $this->assertSame([$id], array_column($this->tool($token, 'get_business_context')['sources'], 'id'));
            $this->artisan('obi:structure', ['source' => $id, 'language' => 'es-CL', 'currency' => 'CLP', 'timezone' => 'America/Santiago'])->assertSuccessful();
            $file = glob("$dir/candidate-*.json")[0];
            $doc = json_decode(file_get_contents($file), true);
            $doc['topics'][] = ['name' => 'quality', 'label' => 'Calidad', 'synonyms' => ['sensor'], 'entities' => ['obi_flow.v_samples'], 'body' => 'Lecturas del sensor.', 'examples' => ['SELECT COUNT(*) AS n FROM obi_flow.v_samples']];
            file_put_contents($file, json_encode($doc));
            $catalog = new Catalog;
            $version = $catalog->manage('import', $id, basename($file));
            $catalog->manage('approve', $version);
            $catalog->manage('activate', $version);

            $ctx = $this->tool($token, 'get_business_context', ['source_id' => $id]);
            $this->assertSame(2, $ctx['schema']);
            $this->assertSame('obi_flow.v_samples', $ctx['items'][0]['name']);
            $args = ['source_id' => $id, 'context_version' => $version];
            $this->get('/v1/context?'.http_build_query($args + ['topic' => 'quality']), ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('items.0.label', 'Calidad');
            $details = $this->tool($token, 'get_business_context', $args + ['entity' => 'obi_flow.v_samples']);
            $this->assertSame(2, $details['schema']);
            $this->assertSame(['id', 'label', 'point'], array_column(array_column(array_filter($details['items'], fn ($item) => $item['kind'] === 'column'), 'value'), 'name'));
            $this->assertStringNotContainsString('password', json_encode($details));
            $q = $args + ['sql' => "SELECT r.id,r.label,r.point FROM obi_flow.v_samples AS r WHERE r.label LIKE 'Señal%' ORDER BY r.id"];
            $ids = $sizes = [];
            $off = 0;
            do {
                $page = $this->both($token, $q + ['page_offset' => $off]);
                $this->assertSame($off, $page['page_offset']);
                $sizes[] = $page['row_count'];
                if ($off === 101) {
                    $this->assertNull($page['rows'][100][2]);
                }
                $ids = array_merge($ids, array_column($page['rows'], 0));
                $off = $page['next_offset'];
            } while ($off !== null && count($ids) < 300);
            $this->assertSame([101, 101, 5], $sizes);
            $this->assertSame(array_map('strval', range(1, 207)), $ids);
            $this->assertSame('Señal ágil', $page['rows'][0][1]);
            $this->assertFalse($page['truncated']);
            $limited = $this->both($token, ['sql' => $q['sql'].' LIMIT 105 OFFSET 10', 'page_offset' => 101] + $args);
            $this->assertSame(4, $limited['row_count']);
            $this->assertSame('112', $limited['rows'][0][0]);
            $this->assertFalse($limited['truncated']);
            $this->both($token, $args + ['sql' => 'SELECT r.password FROM obi_flow.v_samples r'], 422, 'SQL_DENIED');
            $this->both($token, ['context_version' => (string) Str::uuid()] + $q, 409, 'CONTEXT_STALE');
            $audit = json_encode($db->table('obi_business_audit')->get(), JSON_UNESCAPED_UNICODE);
            foreach (['Señal', 'hidden-value', $pass] as $key) {
                $this->assertStringNotContainsString($key, $audit);
            }
        } finally {
            $root->exec("DROP USER 'obi_flow_reader'@'localhost'");
            $root->exec('DROP DATABASE obi_flow');
        }
    }
}
