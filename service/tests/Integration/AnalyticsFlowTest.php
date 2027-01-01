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
        $this->exerciseFlow(false);
    }

    public function test_schema_select_is_limited_to_the_projection_across_transports(): void
    {
        $this->exerciseFlow(true);
    }

    private function exerciseFlow(bool $schemaGrants): void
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
        if ($schemaGrants) {
            config(['installation.grant_mode' => 'schema', 'installation.columns' => config('installation.columns') + [
                'obi_other.units' => ['sample_id', 'unit'],
            ]]);
        }
        $previous = (string) Str::uuid();
        $db->table('obi_sources')->insert(['id' => $previous, 'tenant_id' => $old, 'code' => 'prior', 'driver' => 'retail_memory', 'dialect' => 'sqlite', 'endpoint_ref' => 'memory', 'credential_ref' => 'none', 'policy' => json_encode(Retail::POLICY), 'active' => true]);
        $root->exec('CREATE DATABASE obi_flow CHARACTER SET utf8mb4');
        $root->exec("CREATE USER 'obi_flow_reader'@'localhost' IDENTIFIED BY '$pass'");
        try {
            $root->exec('CREATE TABLE obi_flow.samples (id INT PRIMARY KEY, label VARCHAR(100),point DECIMAL(10,2), password VARCHAR(60))');
            $values = array_map(static fn (int $n) => "($n,'Señal ágil',NULLIF($n,202),'hidden-value')", range(1, 207));
            $root->exec('INSERT INTO obi_flow.samples VALUES '.implode(',', $values));
            if ($schemaGrants) {
                $root->exec('ALTER TABLE obi_flow.samples ADD photo BLOB');
                $root->exec("UPDATE obi_flow.samples SET photo='omitted-blob' WHERE id=1");
            }
            $root->exec('CREATE SQL SECURITY DEFINER VIEW obi_flow.v_samples AS SELECT * FROM obi_flow.samples');
            if ($schemaGrants) {
                $this->grantSchemas($root, $socket, $pass);
            } else {
                $root->exec("GRANT SELECT(id,label,point) ON obi_flow.v_samples TO 'obi_flow_reader'@'localhost'");
            }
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
            $projection = [];
            foreach ($doc['tables'] as $table) {
                $projection[$table['name']] = array_column($table['columns'], 'name');
            }
            $this->assertSame(config('installation.columns'), $projection);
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
            if ($schemaGrants) {
                $this->assertStringNotContainsString('obi_flow.samples', json_encode($ctx));
                $q['sql'] = <<<'SQL'
                    WITH projected AS (
                        SELECT v.* FROM obi_flow.v_samples v
                        WHERE EXISTS (SELECT 1 FROM obi_other.units u WHERE u.sample_id=v.id)
                    )
                    SELECT p.*, u.* FROM projected p JOIN obi_other.units u ON u.sample_id=p.id ORDER BY p.id
                    SQL;
            }
            $ids = $sizes = [];
            $off = 0;
            do {
                $page = $this->both($token, $q + ['page_offset' => $off]);
                $this->assertSame($off, $page['page_offset']);
                $sizes[] = $page['row_count'];
                if ($schemaGrants) {
                    $this->assertSame(['id', 'label', 'point', 'sample_id', 'unit'], array_column($page['columns'], 'name'));
                    $this->assertSame(array_column($page['rows'], 0), array_column($page['rows'], 3));
                    $this->assertSame(['mm'], array_values(array_unique(array_column($page['rows'], 4))));
                    $this->assertStringNotContainsString('hidden-value', json_encode($page));
                }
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
            if ($schemaGrants) {
                // Start a new rate window before the independent negative cases.
                $this->travel(61)->seconds();
                $this->checkProjectionBoundary($root, $token, $args, $q);
            }
            $audit = json_encode($db->table('obi_business_audit')->get(), JSON_UNESCAPED_UNICODE);
            foreach (['Señal', 'hidden-value', $pass] as $key) {
                $this->assertStringNotContainsString($key, $audit);
            }
        } finally {
            $root->exec("DROP USER 'obi_flow_reader'@'localhost'");
            $root->exec('DROP DATABASE obi_flow');
            if ($schemaGrants) {
                $root->exec('DROP DATABASE IF EXISTS obi_other');
            }
        }
    }

    private function grantSchemas(PDO $root, string $socket, #[\SensitiveParameter] string $pass): void
    {
        $account = "'obi_flow_reader'@'localhost'";
        $root->exec('CREATE DATABASE obi_other CHARACTER SET utf8mb4');
        $root->exec('CREATE TABLE obi_other.units (sample_id INT PRIMARY KEY, unit VARCHAR(20), memo VARCHAR(30), details JSON)');
        $root->exec("INSERT INTO obi_other.units SELECT id,'mm','omitted-memo',JSON_OBJECT('key','omitted-json') FROM obi_flow.samples");

        // The raw underscore denotes a pattern even inside SQL identifier quotes.
        $root->exec("GRANT SELECT ON `obi\\_other`.* TO $account");
        $root->exec("GRANT SELECT ON `obi_flow`.* TO $account");
        $this->artisan('obi:install-source')->assertFailed();
        $root->exec("REVOKE SELECT ON `obi_flow`.* FROM $account");
        $root->exec("GRANT SELECT ON `obi\\_flow`.* TO $account");
        config(['installation.grant_mode' => 'columns']);
        $this->artisan('obi:install-source')->assertFailed();
        config(['installation.grant_mode' => 'schema']);

        // The database can read the omitted data. Only the OBI projection is narrow.
        $reader = new PDO('mysql:unix_socket='.$socket, 'obi_flow_reader', $pass);
        $row = $reader->query("SELECT s.password,v.photo,u.memo,JSON_UNQUOTE(JSON_EXTRACT(u.details,'$.key'))
            FROM obi_flow.samples s JOIN obi_flow.v_samples v ON v.id=s.id
            JOIN obi_other.units u ON u.sample_id=v.id WHERE s.id=1")->fetch(PDO::FETCH_NUM);
        $this->assertSame(['hidden-value', 'omitted-blob', 'omitted-memo', 'omitted-json'], $row);
    }

    private function checkProjectionBoundary(PDO $root, string $token, array $args, array $read): void
    {
        foreach ([
            'SELECT id FROM obi_flow.samples',
            'SELECT r.photo AS label FROM obi_flow.v_samples r',
            'SELECT u.memo AS unit FROM obi_other.units u',
            "SELECT JSON_EXTRACT(u.details,'$.key') AS label FROM obi_other.units u",
            'WITH hidden AS (SELECT * FROM obi_other.units) SELECT memo FROM hidden',
            'SELECT id FROM obi_flow.v_samples WHERE EXISTS (SELECT 1 FROM obi_other.units u WHERE u.memo IS NULL)',
            'UPDATE obi_other.units SET unit=unit WHERE sample_id=1',
        ] as $sql) {
            $this->both($token, $args + ['sql' => $sql], 422, 'SQL_DENIED');
        }
        foreach ([
            ["'obi_flow_reader'@'localhost'", 'SELECT ON `obi\\_unlisted`.*'],
            ["'obi_flow_reader'@'localhost'", 'UPDATE ON obi_other.units'],
            ['PUBLIC', 'INSERT ON obi_flow.samples'],
        ] as [$subject, $permission]) {
            $root->exec("GRANT $permission TO $subject");
            try {
                $this->both($token, $read, 503, 'SOURCE_UNAVAILABLE');
            } finally {
                $root->exec("REVOKE $permission FROM $subject");
            }
        }
        $this->assertSame(101, $this->both($token, $read)['row_count']);
    }
}
