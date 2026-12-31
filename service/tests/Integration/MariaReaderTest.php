<?php

namespace Tests\Integration;

use App\Context\Catalog;
use App\Query\MariaReader;
use App\Query\MariaSession;
use App\Query\ReaderProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;
use Tests\Feature\OAuthTestCase;

final class MariaReaderTest extends OAuthTestCase
{
    private PDO $root;

    private string $dir;

    private MariaReader $reader;

    private function provision(string $suffix, string $email): array
    {
        $name = 'obi_'.$suffix;
        $pass = bin2hex(random_bytes(32));
        $this->root->exec("CREATE DATABASE $name");
        $this->root->exec("CREATE USER '$name'@'localhost' IDENTIFIED BY '$pass'");
        $this->root->exec("CREATE TABLE $name.jobs (id BIGINT UNSIGNED NOT NULL PRIMARY KEY,state VARCHAR(900) NOT NULL,closed_on DATE NULL,hidden INT) ENGINE=InnoDB");
        $this->root->exec("CREATE TABLE $name.parts (id INT NOT NULL PRIMARY KEY,job_id BIGINT UNSIGNED NOT NULL,cost DECIMAL(30,4) NOT NULL) ENGINE=InnoDB");
        $this->root->exec("INSERT INTO $name.jobs VALUES (1,'$suffix',NULL,0),(2,REPEAT('x',850),'2026-01-01',0),(18446744073709551614,'closed',NULL,0)");
        $this->root->exec("INSERT INTO $name.parts VALUES (1,1,12345678901234567890.1234),(2,1,1.0000)");
        $this->root->exec("GRANT SELECT (id,state,closed_on) ON $name.jobs TO '$name'@'localhost'");
        $this->root->exec("GRANT SELECT (id,job_id,cost) ON $name.parts TO '$name'@'localhost'");
        $db = DB::connection('obi_control');
        $user = $this->createPilotUser($email);
        $tenant = (string) Str::uuid();
        $principal = (string) Str::uuid();
        $id = (string) Str::uuid();
        $db->table('obi_tenants')->insert(['id' => $tenant, 'active' => true]);
        $db->table('obi_principals')->insert(['id' => $principal, 'issuer' => 'https://obi.test', 'subject' => $user->id, 'active' => true]);
        $db->table('obi_memberships')->insert(['id' => (string) Str::uuid(), 'principal_id' => $principal, 'tenant_id' => $tenant, 'role' => 'reader', 'active' => true]);
        $db->table('obi_sources')->insert(['id' => $id, 'tenant_id' => $tenant, 'active' => true, 'code' => 'workshop', 'driver' => 'mariadb', 'dialect' => 'mariadb', 'endpoint_ref' => 'fixture', 'credential_ref' => $name,
            'policy' => json_encode(['version' => 1, 'allowlist' => ['jobs', 'parts'], 'rows' => 2, 'seconds' => 1, 'bytes' => 650])]);
        $raw = json_encode($pass);
        file_put_contents($this->dir.'/'.$name.'.json', $raw);
        chmod($this->dir.'/'.$name.'.json', 0600);
        config(["readers.profiles.$id" => ['schema' => $name, 'user' => $name, 'credential_ref' => $name, 'digest' => hash('sha256', $raw),
            'columns' => ['jobs' => ['id', 'state', 'closed_on'], 'parts' => ['id', 'job_id', 'cost']]]]);
        $doc = json_decode(file_get_contents(base_path('tests/Fixtures/workshop.json')));
        $doc->tables[0]->kind = 'table';
        file_put_contents($this->dir.'/draft.json', json_encode($doc));
        chmod($this->dir.'/draft.json', 0600);
        $catalog = new Catalog;
        $v = $catalog->manage('import', $id, 'draft.json');
        $catalog->manage('approve', $v);
        $catalog->manage('activate', $v);

        return [$id, $v];
    }

    private function identity(string $client, string $email): Request
    {
        $this->app['auth']->guard('web')->logout();
        $this->loginThroughForm($email)->assertRedirect();
        $r = Request::create('/mcp', 'POST');
        $r->headers->set('Authorization', 'Bearer '.$this->obtainToken($client)['access_token']);

        return $r;
    }

    private function denied(callable $fn, string $expected = 'SOURCE_UNAVAILABLE'): void
    {
        try {
            $fn();
            $this->fail('Expected denial');
        } catch (RuntimeException $e) {
            $this->assertSame($expected, $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    private function transports(Request $identity, string $own, string $other, string $expected, string $sql): void
    {
        $token = $identity->bearerToken();
        $headers = ['Authorization' => 'Bearer '.$token];
        $tool = function (string $name, array $args = []) use ($token) {
            $call = $this->callPayload();
            $call['params'] = ['name' => $name, 'arguments' => (object) $args];

            return $this->mcp($call, $token)->assertOk()->json('result.structuredContent');
        };
        $audit = DB::connection('obi_control')->table('obi_business_audit');
        $catalog = $this->get('/v1/context', $headers)->assertOk()->json('sources');
        $this->assertSame([$own], array_column($catalog, 'id'));
        $this->assertSame($catalog, $tool('get_business_context')['sources']);
        $context = $this->get('/v1/context?source_id='.$own, $headers)->assertOk()->json();
        $mcp = $tool('get_business_context', ['source_id' => $own]);
        unset($context['request_id'],$mcp['request_id']);
        $this->assertEquals($context, $mcp);
        $args = ['source_id' => $own, 'context_version' => $context['context_version'], 'sql' => $sql];
        $rest = $this->postJson('/v1/query', $args, $headers)->assertOk()->json();
        $result = $tool('execute_query', $args);
        $this->assertSame([[$expected, null]], $rest['rows']);
        foreach (['source_id', 'context_version', 'rows', 'columns', 'row_count', 'truncated', 'warnings'] as $key) {
            $this->assertSame($rest[$key], $result[$key]);
        }
        foreach ([$rest, $result] as $out) {
            $this->assertLessThanOrEqual(650, strlen(json_encode($out)));
            $event = (clone $audit)->where('request_id', $out['request_id'])->sole();
            $this->assertSame('OK', $event->status);
            $this->assertSame($own, $event->source_id);
            $this->assertSame(1, $event->rows);
            $this->assertSame(64, strlen($event->query_fingerprint));
        }
        $partial = $tool('execute_query', ['sql' => 'SELECT j.id FROM jobs AS j ORDER BY j.id DESC'] + $args);
        $this->assertTrue($partial['truncated']);
        $this->assertContains('PARTIAL_RESULT_REFINE_QUERY', $partial['warnings']);
        foreach ([['source_id' => $other], ['context_version' => (string) Str::uuid()], ['sql' => 'SELECT jobs.hidden FROM jobs'], ['sql' => 'DELETE FROM jobs']] as $index => $change) {
            $error = ['FORBIDDEN', 'CONTEXT_STALE', 'SQL_DENIED', 'SQL_DENIED'][$index];
            $this->postJson('/v1/query', $change + $args, $headers)->assertStatus([403, 409, 422, 422][$index])->assertJsonPath('error.code', $error);
            $this->assertSame($error, $tool('execute_query', $change + $args)['error']['code']);
        }
        $this->assertStringNotContainsString($expected, json_encode($audit->get()));
        $this->assertStringNotContainsString('SELECT', json_encode($audit->get()));
        $this->assertSame(0, (clone $audit)->where('status', 'PENDING')->count());
        $this->freezeTime();
        $this->travel(61)->seconds();
        for ($n = 0; $n < 30; $n++) {
            $this->get('/v1/context', $headers)->assertOk();
        }
        $this->assertSame('RATE_LIMIT', $tool('execute_query', $args)['error']['code']);
        $this->postJson('/v1/query', $args, $headers)->assertStatus(429);
        $this->travelBack();
    }

    public function test_disposable_mariadb_only(): void
    {
        $socket = getenv('OBI_TEST_SOCKET');
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertMatchesRegularExpression('~^/tmp/obi-ci-[a-zA-Z0-9]{8}/db\.sock$~D', (string) $socket);
        $this->assertSame($socket, realpath($socket));
        $this->root = new PDO('mysql:unix_socket='.$socket, 'root', '');
        $this->assertSame(1, (int) $this->root->query('SELECT @@skip_networking')->fetchColumn());
        $this->assertSame(0, (int) $this->root->query("SELECT COUNT(*) FROM mysql.global_priv WHERE User='PUBLIC' AND JSON_VALUE(Priv,'$.access')<>0")->fetchColumn());
        $this->enableOAuth();
        $this->dir = $this->makeTempDir('read');
        config(['context.directory' => $this->dir, 'context.web_roots' => [$this->makeTempDir('site')],
            'registry.endpoints' => ['fixture' => ['mode' => 'socket', 'path' => $socket]]]);
        [$a,$v] = $this->provision('alpha', 'alpha@example.test');
        [$b,$w] = $this->provision('beta', 'beta@example.test');
        $client = $this->createStaticClient();
        $first = $this->identity($client, 'alpha@example.test');
        $second = $this->identity($client, 'beta@example.test');
        $this->app['env'] = 'testing';
        $this->reader = app(MariaReader::class);
        $q = 'SELECT j.state, j.closed_on FROM jobs AS j WHERE j.id = 1';
        $read = fn () => $this->reader->query($first, $a, $v, $q);
        $this->assertSame([['alpha', null]], $read()['rows']);
        $this->assertSame([['beta', null]], $this->reader->query($second, $b, $w, $q)['rows']);
        $this->denied(fn () => $this->reader->query($first, $b, $w, $q), 'FORBIDDEN');
        $this->denied(fn () => $this->reader->query($first, $a, $w, $q), 'CONTEXT_STALE');
        $this->denied(fn () => $this->reader->query($first, $a, $v, 'SELECT jobs.hidden FROM jobs'), 'SQL_DENIED');
        $joined = $this->reader->query($first, $a, $v, "SELECT j.state, SUM(p.cost) AS gross FROM jobs AS j JOIN parts AS p ON j.id = p.job_id WHERE j.state = 'alpha' GROUP BY j.state HAVING SUM(p.cost) > 1 ORDER BY j.state DESC");
        $this->assertSame([['alpha', '12345678901234567891.1234']], $joined['rows']);
        config(['obi.business_enabled' => true]);
        $this->transports($first, $a, $b, 'alpha', $q);
        $this->transports($second, $b, $a, 'beta', $q);
        $limited = $this->reader->query($first, $a, $v, 'SELECT j.id FROM jobs AS j ORDER BY j.id DESC');
        $this->assertSame('18446744073709551614', $limited['rows'][0][0]);
        $this->assertTrue($limited['truncated']);
        $this->assertSame(2, $limited['row_count']);
        $bytes = $this->reader->query($first, $a, $v, 'SELECT j.state FROM jobs AS j ORDER BY j.id ASC');
        $this->assertTrue($bytes['truncated']);
        $this->assertSame(1, $bytes['row_count']);
        $this->assertSame(strlen(json_encode($bytes)), $bytes['bytes']);
        $this->assertLessThanOrEqual(650, $bytes['bytes']);
        $profile = ReaderProfile::resolve($a);
        $pdo = $profile->connect();
        foreach (['DELETE FROM jobs', 'SELECT hidden FROM jobs', 'SELECT id FROM obi_beta.jobs'] as $denied) {
            try {
                $pdo->exec($denied);
                $this->fail('Unexpected grant');
            } catch (PDOException $e) {
                $this->assertContains($e->errorInfo[1], [1142, 1143]);
            }
        }
        unset($pdo);
        $session = new MariaSession;
        try {
            $session->run($profile, function (PDO $db) use ($read) {
                $this->denied($read);
                $db->query('SELECT SLEEP(3)')->fetchAll();
            });
            $this->fail('Missing timeout');
        } catch (PDOException $e) {
            $this->assertSame(1969, $e->errorInfo[1]);
        }
        $this->assertSame('alpha', $read()['rows'][0][0]);
        $this->artisan('obi:structure', ['source' => $a, 'language' => 'es', 'currency' => 'CLP', 'timezone' => 'UTC'])->assertSuccessful();
        $files = glob($this->dir.'/candidate-*.json');
        $this->assertCount(1, $files);
        $content = file_get_contents($files[0]);
        foreach (['hidden', 'alpha', '123456789', 'private_marker'] as $value) {
            $this->assertStringNotContainsString($value, $content);
        }
        $draft = (new Catalog)->manage('import', $a, basename($files[0]));
        $this->assertNotSame($v, $draft);
        $this->root->exec("GRANT INSERT ON obi_alpha.jobs TO 'obi_alpha'@'localhost'");
        $this->denied($read);
        $this->root->exec("REVOKE INSERT ON obi_alpha.jobs FROM 'obi_alpha'@'localhost'");
        $this->root->exec("REVOKE SELECT (cost) ON obi_alpha.parts FROM 'obi_alpha'@'localhost'");
        $this->denied($read);
        $this->root->exec("GRANT SELECT (cost) ON obi_alpha.parts TO 'obi_alpha'@'localhost'");
        $this->assertSame(1, $read()['row_count']);
        $this->root->exec("DROP USER 'obi_alpha'@'localhost'");
        $this->denied($read);
        file_put_contents($this->dir.'/obi_alpha.json', 'null');
        $this->denied($read);
        config(["readers.profiles.$a.schema" => 'obi_wrong']);
        $this->denied($read, 'CONTEXT_STALE');
    }
}
