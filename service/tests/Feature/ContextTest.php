<?php

namespace Tests\Feature;

use App\Business\Audit;
use App\Context\BusinessContext;
use App\Context\Metadata;
use App\Context\Section;
use App\Query\MariaReader;
use App\Query\ReadAdapter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class ContextTest extends OAuthTestCase
{
    private Connection $db;

    private string $dir;

    private string $json;

    private BusinessContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableOAuth();
        $this->dir = $this->makeTempDir('obi-private');
        $this->json = file_get_contents(base_path('tests/Fixtures/workshop.json'));
        config(['context.web_roots' => [$this->makeTempDir('custom-web')], 'context.directory' => $this->dir, 'registry.endpoints' => ['fixture' => ['mode' => 'loopback', 'host' => '127.0.0.1', 'port' => 3306]]]);
        $this->db = DB::connection('obi_control');
        $this->context = app(BusinessContext::class);
    }

    private function company(string $email = self::PILOT_EMAIL): array
    {
        $user = $this->createPilotUser($email);
        $ids = [];
        foreach (['tenant', 'principal', 'membership', 'source'] as $type) {
            $ids[$type] = (string) Str::uuid();
            $fields = match ($type) {
                'tenant' => [],
                'principal' => ['subject' => $user->id, 'issuer' => 'https://obi.test'],
                'membership' => ['tenant_id' => $ids['tenant'], 'principal_id' => $ids['principal'], 'role' => 'reader'],
                'source' => ['tenant_id' => $ids['tenant'], 'code' => 'workshop', 'driver' => 'mariadb', 'dialect' => 'mariadb',
                    'endpoint_ref' => 'fixture', 'credential_ref' => 'private_marker',
                    'policy' => json_encode(['version' => 1, 'allowlist' => ['jobs', 'parts'], 'rows' => 100, 'seconds' => 2, 'bytes' => 1024])],
            };
            $this->db->table('obi_'.$type.'s')->insert(['id' => $ids[$type], 'active' => true] + $fields);
        }

        return $ids;
    }

    private function requestFor(string $client, string $email = self::PILOT_EMAIL): Request
    {
        $this->app['auth']->guard('web')->logout();
        $this->loginThroughForm($email)->assertRedirect();
        $token = $this->obtainToken($client)['access_token'];
        $request = Request::create('/mcp', 'POST', ['tenant_id' => 'spoof', 'role' => 'admin']);
        $request->headers->set('Authorization', 'Bearer '.$token);

        return $request;
    }

    private function action(string $action, string $id, bool $ok = true, string $name = 'input.json'): void
    {
        $cmd = $this->artisan('obi:context', compact('action', 'id'))
            ->doesntExpectOutputToContain($this->dir)->doesntExpectOutputToContain('private_marker')
            ->doesntExpectOutputToContain('Órdenes');
        if ($action === 'import') {
            $cmd->expectsQuestion('Private filename', $name);
        }
        if ($ok) {
            $cmd->assertSuccessful();
        } else {
            $cmd->expectsOutput('Context operation denied.')->assertFailed();
        }
    }

    private function write(string $json): void
    {
        file_put_contents($this->dir.'/input.json', $json);
        chmod($this->dir.'/input.json', 0600);
    }

    private function draft(string $source, ?string $json = null): string
    {
        $this->write($json ?? $this->json);
        $this->action('import', $source);

        return $this->db->table('obi_contexts')->where('source_id', $source)->where('state', 'draft')->sole()->version;
    }

    private function publish(string $source, ?string $json = null): string
    {
        $v = $this->draft($source, $json);
        $this->action('approve', $v);
        $this->action('activate', $v);

        return $v;
    }

    private function reject(callable $operation, string $message = 'CONTEXT_STALE'): void
    {
        try {
            $operation();
            $this->fail('Unexpected access');
        } catch (AuthorizationException|RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_pkce_publication_isolation_and_lifecycle(): void
    {
        $ids = $this->company();
        $a = $ids['source'];
        $b = $this->company('second@example.test')['source'];
        $client = $this->createStaticClient();
        $req = $this->requestFor($client);
        $ctx = $this->context;
        $this->assertSame(['sources' => [['id' => $a, 'code' => 'workshop', 'dialect' => 'mariadb']]], $ctx->read($req));
        $v = $this->draft($a);
        $this->action('activate', $v, false);
        $this->reject(fn () => $ctx->read($req, $a));
        $this->artisan('obi:context', ['action' => 'review', 'id' => $v])->expectsOutput($a.' draft '.hash('sha256', $this->json))->assertSuccessful();
        $this->action('approve', $v);
        $this->reject(fn () => $ctx->read($req, $a));
        $this->action('activate', $v);
        $ctx->assertCurrent($req, $a, $v);
        $data = $ctx->read($req, $a);
        $this->assertSame('jobs', $data['tables'][0]->name);
        $this->assertSame('parts_cost', $data['metrics'][0]->name);
        $this->assertSame(100, $data['limits']['rows']);
        foreach (['private_marker', 'fixture', '127.0.0.1', 'endpoint_ref', 'credential_ref', $b] as $private) {
            $this->assertStringNotContainsString($private, json_encode($data));
        }
        $this->assertArrayNotHasKey('tables', $ctx->read($req, $a, Section::Semantics));
        $structure = $ctx->read($req, $a, Section::Structure);
        $this->assertArrayNotHasKey('metrics', $structure);
        $this->assertSame($data['unverified'], $structure['unverified']);
        $this->assertSame('unverified', $structure['missing_definitions']);
        $this->assertNull(Section::tryFrom('tables.0'));
        $foreign = $this->publish($b);
        $this->reject(fn () => $ctx->assertCurrent($req, $b, $foreign), 'FORBIDDEN');
        $this->reject(fn () => $ctx->assertCurrent($req, $a, $foreign));
        $other = $this->requestFor($client, 'second@example.test');
        $ctx->assertCurrent($other, $b, $foreign);
        $this->reject(fn () => $ctx->read($other, $a), 'FORBIDDEN');
        $next = $this->publish($a, str_replace('Repuestos', 'Piezas', $this->json));
        $this->reject(fn () => $ctx->assertCurrent($req, $a, $v));
        $this->action('activate', $v, false);
        $this->assertSame('Piezas', $ctx->read($req, $a)['tables'][1]->label);
        $this->assertSame('replaced', $this->db->table('obi_contexts')->where('version', $v)->value('state'));
        foreach ($ids as $type => $id) {
            $query = $this->db->table('obi_'.$type.'s')->where('id', $id);
            $query->update(['active' => false]);
            $this->reject(fn () => $ctx->assertCurrent($req, $a, $next), 'FORBIDDEN');
            $query->update(['active' => true]);
        }
        $this->action('revoke', $next);
        $this->reject(fn () => $ctx->read($req, $a));
        $this->action('activate', $next, false);
        $this->assertSame(3, $this->db->table('obi_contexts')->count());
    }

    public function test_binding_expiry_and_output_limits(): void
    {
        $a = $this->company()['source'];
        $req = $this->requestFor($this->createStaticClient());
        $v = $this->publish($a);
        $query = $this->db->table('obi_sources')->where('id', $a);
        $original = $query->sole();
        $draft = $this->draft($a);
        $query->update(['policy' => str_replace('"rows":100', '"rows":99', $original->policy)]);
        $this->action('approve', $draft, false);
        $this->reject(fn () => $this->context->assertCurrent($req, $a, $v));
        $query->update(['policy' => $original->policy, 'dialect' => 'unsupported']);
        $this->reject(fn () => $this->context->read($req, $a), 'FORBIDDEN');
        $query->update(['dialect' => 'mariadb', 'credential_ref' => 'changed']);
        $this->reject(fn () => $this->context->read($req, $a));
        $query->update(['credential_ref' => $original->credential_ref]);
        config(['registry.endpoints.fixture.port' => 3307]);
        $this->reject(fn () => $this->context->read($req, $a));
        config(['registry.endpoints.fixture.port' => 3306]);
        $this->action('revoke', $draft);
        $this->db->table('obi_contexts')->where('version', $v)->update(['expires_at' => now()->timestamp]);
        $this->reject(fn () => $this->context->read($req, $a));
        $doc = json_decode($this->json, true);
        foreach (['limitations', 'include', 'exclude', 'unverified'] as $key) {
            $doc[$key] = array_map(fn ($n) => $n.str_repeat('á ', 160), range(1, 32));
        }
        $this->publish($a, json_encode($doc, JSON_UNESCAPED_UNICODE));
        $this->reject(fn () => $this->context->read($req, $a), 'CONTEXT_TOO_LARGE');
    }

    public function test_invalid_json_schema_sensitive_content_and_limits(): void
    {
        $a = $this->company()['source'];
        $base = json_decode($this->json, true);
        $bad = ['{', '[]', str_pad($this->json, 131073), str_replace('"schema":', '"schema":1,"schema":', $this->json)];
        foreach ([
            ['tables.0.name', 'hidden'], ['tables.0.key', ['unknown']], ['tables.0.columns.0.name', '*'],
            ['tables.0.columns.1.name', 'id'], ['tables.1.name', 'jobs'], ['tables.0.columns.0.nullable', true],
            ['tables.0.columns.1.type', 'unknown'], ['tables.0.columns.0.sample', 'private_marker'],
            ['tables.0.columns.0.name', 'password'], ['metrics.0.columns', ['parts.hidden']],
            ['metrics.0.formula', 'SELECT cost FROM parts'], ['metrics.0.formula', 'mysql:host=private_marker'],
            ['metrics.0.formula', 'db.example.test'], ['relationships.0.from', ['hidden.id']],
            ['relationships.0.to', ['jobs.state']], ['relationships.0.cardinality', 'many-to-many'],
            ['states.0.column', 'jobs.hidden'], ['dates.0.column', 'parts.cost'], ['currency', 'clp'],
            ['dialect', 'sqlite'], ['timezone', 'Imaginary/City'], ['language', 'es_MX'],
            ['records', [['private_marker']]], ['credentials', 'private_marker'], ['host', 'private_marker'],
            ['tables.0.columns', []], ['include', range(0, 32)], ['unverified', [str_repeat('x ', 260)]],
            ['metrics.1', $base['metrics'][0]], ['states.1', $base['states'][0]],
        ] as [$path,$value]) {
            $doc = $base;
            data_set($doc, $path, $value);
            $bad[] = json_encode($doc);
        }
        foreach ($bad as $json) {
            $this->write($json);
            $this->action('import', $a, false);
        }
        $this->assertSame(0, $this->db->table('obi_contexts')->count());
    }

    public function test_private_files_and_public_roots(): void
    {
        $a = $this->company()['source'];
        $this->write($this->json);
        $outside = $this->makeTempFile('outside', $this->json);
        symlink($outside, $this->dir.'/link.json');
        foreach (['link.json', '../input.json', $outside, 'none.json', 'php://input'] as $name) {
            $this->action('import', $a, false, $name);
        }
        $alias = $this->makeTempDir('alias');
        symlink($this->dir, $alias.'/linked');
        config(['context.directory' => $alias.'/linked']);
        $this->action('import', $a, false);
        config(['context.directory' => $this->dir, 'context.web_roots' => [$alias.'/linked']]);
        $this->action('import', $a, false);
        config(['context.web_roots' => [$alias]]);
        chmod($this->dir.'/input.json', 0644);
        $this->action('import', $a, false);
        chmod($this->dir.'/input.json', 0600);
        link($this->dir.'/input.json', $this->dir.'/other.json');
        $this->action('import', $a, false);
        $this->assertSame(0, $this->db->table('obi_contexts')->count());
    }

    public function test_snapshot_immutability_and_rollback(): void
    {
        $a = $this->company()['source'];
        $v = $this->publish($a);
        try {
            $this->db->table('obi_contexts')->where('version', $v)->update(['document' => '{}']);
            $this->fail('Snapshot changed');
        } catch (QueryException) {
            $this->assertSame($this->json, $this->db->table('obi_contexts')->sole()->document);
        }
        $candidate = $this->draft($a);
        $this->action('approve', $candidate);
        // A failed activation must roll back retirement of the previous version.
        $this->db->statement("CREATE TRIGGER stop_activation BEFORE UPDATE OF state ON obi_contexts WHEN NEW.state='active' BEGIN SELECT RAISE(ABORT,'fixture'); END");
        $this->action('activate', $candidate, false);
        $this->assertSame($v, $this->db->table('obi_contexts')->where('state', 'active')->sole()->version);
        $migration = require database_path('control-migrations/2026_12_31_000002_create_contexts.php');
        $migration->down();
        $this->assertFalse($this->db->getSchemaBuilder()->hasTable('obi_contexts'));
        $this->assertSame($a, $this->db->table('obi_sources')->sole()->id);
        $migration->up();
        $this->assertSame(0, $this->db->table('obi_contexts')->count());
    }

    public function test_staging_requires_explicit_disjoint_web_roots(): void
    {
        $this->assertTrue(app()->environment('staging'));
        $id = $this->company()['source'];
        $this->write($this->json);
        $web = $this->makeTempDir('custom.example.test');
        $alias = $this->makeTempDir('alias');
        symlink($this->dir, $alias.'/linked');
        mkdir($this->dir.'/nested', 0700);
        foreach ([null, [], $web, ['bad' => $web], [$web, ''], [$web, false], ['relative'],
            [$web.'/missing'], [$this->dir.'/input.json'], [$this->dir], [$this->dir.'/nested'],
            [$alias.'/linked'], [$this->dir.'/nested/..']] as $roots) {
            config(['context.web_roots' => $roots]);
            $this->action('import', $id, false);
        }
        $private = $this->dir;
        $this->dir = $web.'/private';
        mkdir($this->dir, 0700);
        $this->write($this->json);
        config(['context.directory' => $this->dir, 'context.web_roots' => [$web]]);
        $this->action('import', $id, false);
        $this->dir = $private;
        config(['context.directory' => $private]);
        $this->action('import', $id);
        $this->assertSame(1, $this->db->table('obi_contexts')->count());
    }

    public function test_mixed_case_composite_keys_typed_domains_and_natural_text(): void
    {
        $a = $this->company()['source'];
        $query = $this->db->table('obi_sources')->where('id', $a);
        $policy = json_decode($query->value('policy'), true);
        $policy['allowlist'] = ['_Lotes', 'StockDiario'];
        $query->update(['policy' => json_encode($policy)]);
        $json = file_get_contents(base_path('tests/Fixtures/nursery.json'));
        $doc = json_decode($json, true);
        $req = $this->requestFor($this->createStaticClient());
        $v = $this->publish($a, $json);
        $data = $this->context->read($req, $a, version: $v);
        $this->assertNull($data['tables'][1]->key);
        $this->assertSame(['Sede', 'LoteID'], $data['tables'][0]->key);
        $this->assertSame([0, 1, false, true, 'En proceso', 'PENDIENTE'], array_column($data['states'], 'code'));
        $this->assertSame($doc['metrics'][0]['formula'], $data['metrics'][0]->formula);
        $this->assertSame($doc['metrics'][0]['definition'], $data['metrics'][0]->definition);
        $unknown = $doc;
        $unknown['tables'][0]['key'] = null;
        $unknown['relationships'][0]['cardinality'] = 'unknown';
        $this->publish($a, json_encode($unknown));
        $this->assertSame('unknown', $this->context->read($req, $a)['relationships'][0]->cardinality);
        foreach ([
            ['tables.0.name', '_lotes'], ['tables.0.name', '_Lot*'], ['tables.0.key', ['Sede', 'Sede']],
            ['tables.0.key', []], ['tables.0.key', ['Sede', 'missing']], ['tables.0.key', null],
            ['tables.0.columns.1.nullable', true], ['tables.0.columns.2.name', 'PASSWORD'],
            ['relationships.0.from', ['StockDiario.Site']], ['relationships.0.from', ['StockDiario.Site', 'StockDiario.Site']],
            ['relationships.0.from', ['StockDiario.Site', '_Lotes.Fase']],
            ['relationships.0.to', ['_Lotes.LoteID', '_Lotes.Sede']],
            ['relationships.0.to', ['_Lotes.Sede', '_Lotes.Hidden']], ['relationships.0.cardinality', 'one-to-one'],
            ['relationships.1', $doc['relationships'][0]], ['tables.1.columns.0.type', 'decimal'],
            ['states.0.code', '0'], ['states.0.code', false], ['states.0.code', 1.5], ['states.1.code', 0],
            ['states.2.code', 0], ['states.3.code', 'true'], ['states.4.code', 1], ['states.4.code', str_repeat('a', 65)],
            ['states.4.code', 'DROP TABLE orders'], ['states.4.column', 'StockDiario.Hidden'],
            ['metrics.0.formula', 'https://example.test/'], ['metrics.0.formula', 'password=private_marker'],
            ['metrics.0.formula', 'DROP TABLE orders'], ['metrics.0.formula', "ordinary\ntext"],
            ['metrics.0.formula', 'UPDATE orders SET cost=5'], ['metrics.0.formula', 'SELECT 1'],
            ['metrics.0.formula', 'SELECT NOW()'], ['metrics.0.formula', 'USE warehouse;'],
        ] as [$path,$value]) {
            $bad = $doc;
            data_set($bad, $path, $value);
            $this->write(json_encode($bad));
            $this->action('import', $a, false);
        }
        $this->assertSame(2, $this->db->table('obi_contexts')->count());
    }

    public function test_table_count_and_exact_allowlist(): void
    {
        $doc = json_decode($this->json, true);
        $view = $doc['tables'][0];
        $view['key'] = null;
        $doc['tables'] = $doc['relationships'] = $doc['states'] = $doc['dates'] = $doc['metrics'] = [];
        for ($i = 0; $i < 100; $i++) {
            $view['name'] = '_View'.$i;
            $doc['tables'][] = $view;
        }
        $allowed = array_column($doc['tables'], 'name');
        $this->assertCount(100, Metadata::parse(json_encode($doc), $allowed)->tables);
        foreach (['_view0', '_View0.*', '_View0 ', '_View0.abc', '"view"', str_repeat('x', 65)] as $name) {
            $bad = $doc;
            $bad['tables'][0]['name'] = $name;
            try {
                Metadata::parse(json_encode($bad), $allowed);
                $this->fail('Unexpected name');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('INVALID_CONTEXT', $e->getMessage());
            }
        }
        $view['name'] = '_Last';
        $doc['tables'][] = $view;
        $this->expectException(\InvalidArgumentException::class);
        Metadata::parse(json_encode($doc), [...$allowed, '_Last']);
    }

    public function test_reader_rejects_before_network_and_binds_private_profile(): void
    {
        $a = $this->company()['source'];
        $b = $this->company('other@example.test')['source'];
        $req = $this->requestFor($this->createStaticClient());
        $reader = app(MariaReader::class);
        $sql = 'SELECT jobs.id FROM jobs';
        $version = $this->publish($a);
        $this->reject(fn () => $reader->query($req, $b, $version, $sql), 'FORBIDDEN');
        $this->reject(fn () => $reader->query($req, $a, $version, $sql), 'SOURCE_UNAVAILABLE');
        config(['registry.endpoints.fixture' => ['mode' => 'socket', 'path' => '/fake/reader.sock'],
            "readers.profiles.$a" => ['schema' => 'obi_one', 'user' => 'obi_reader', 'credential_ref' => 'private_marker',
                'digest' => hash('sha256', random_bytes(32)), 'columns' => ['jobs' => ['id', 'state', 'closed_on'], 'parts' => ['id', 'job_id', 'cost']]]]);
        $this->reject(fn () => $reader->query($req, $a, $version, $sql));
        $v = $this->publish($a);
        $this->reject(fn () => $reader->query($req, $a, $v, 'SELECT jobs.hidden FROM jobs'), 'SQL_DENIED');
        $this->reject(fn () => $reader->query($req, $a, $v, $sql), 'SOURCE_UNAVAILABLE');
        config(["readers.profiles.$a.digest" => hash('sha256', random_bytes(32))]);
        $this->reject(fn () => $reader->query($req, $a, $v, $sql));
        $this->action('revoke', $v);
        $this->reject(fn () => $reader->query($req, $a, $v, $sql));
    }

    public function test_business_gate_closed_inputs_and_shared_quota(): void
    {
        $a = $this->company()['source'];
        $token = $this->requestFor($this->createStaticClient())->bearerToken();
        $v = $this->publish($a);
        $headers = ['Authorization' => 'Bearer '.$token];
        $url = '/v1/context?source_id='.$a;
        config(['obi.business_enabled' => true]);
        $this->get($url, $headers)->assertNotFound();
        $this->mcp($this->listPayload(), $token)->assertDontSee('execute_query');
        $this->app['env'] = 'testing';
        config(['obi.business_enabled' => false]);
        $this->get($url, $headers)->assertNotFound();
        config(['obi.business_enabled' => true]);
        $this->get($url)->assertUnauthorized()->assertJsonPath('error.code', 'AUTH_REQUIRED');
        $list = collect($this->mcp($this->listPayload(), $token)->assertOk()->json('result.tools'))->keyBy('name');
        foreach (['get_business_context', 'execute_query'] as $name) {
            $this->assertTrue($list[$name]['annotations']['readOnlyHint']);
            $this->assertFalse($list[$name]['inputSchema']['additionalProperties']);
        }
        $this->get($url.'&section=structure', $headers)->assertOk()->assertJsonPath('context_version', $v)->assertJsonMissingPath('metrics');
        $this->get($url.'&tenant_id=bad', $headers)->assertStatus(422);
        $args = ['source_id' => $a, 'sql' => "SELECT j.state FROM jobs AS j WHERE j.state = 'sensitive_marker'", 'context_version' => $v];
        $this->postJson('/v1/query', $args + ['limit' => 400], $headers)->assertStatus(422);
        $this->postJson('/v1/query', array_replace($args, ['context_version' => (string) Str::uuid()]), $headers)->assertStatus(409);
        $call = $this->callPayload();
        $call['params'] = ['name' => 'execute_query', 'arguments' => $args + ['credential_ref' => 'private_marker']];
        $this->mcp($call, $token)->assertOk()->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.error.code', 'INVALID_INPUT');
        $audit = $this->db->table('obi_business_audit');
        $this->assertSame(5, $audit->count());
        $this->assertStringNotContainsString('marker', json_encode($audit->get()));
        $this->freezeTime();
        $this->travel(61)->seconds();
        for ($i = 0; $i < 30; $i++) {
            $this->get('/v1/context', $headers)->assertOk();
        }
        $call['params'] = ['name' => 'get_business_context', 'arguments' => ['source_id' => $a]];
        $this->mcp($call, $token)->assertJsonPath('result.structuredContent.error.code', 'RATE_LIMIT');
        $this->assertSame(1, $audit->where('status', 'RATE_LIMIT')->count());
        $this->travel(61)->seconds();
        $this->db->getSchemaBuilder()->drop('obi_business_audit');
        $this->get($url, $headers)->assertStatus(500)->assertJsonPath('error.code', 'INTERNAL_ERROR')->assertDontSee('obi_business_audit');
    }

    public function test_source_quota_spans_principals(): void
    {
        $this->freezeTime();
        $audit = new Audit;
        $source = (string) Str::uuid();
        $scope = ['tenant_id' => (string) Str::uuid()];
        for ($i = 0; $i <= 60; $i++) {
            $scope['principal_id'] = (string) Str::uuid();
            $this->assertSame($i < 60, $audit->reserve((string) Str::uuid(), $scope, $source, 'execute_query'));
        }
        $this->assertTrue($audit->reserve((string) Str::uuid(), $scope, (string) Str::uuid(), 'execute_query'));
    }

    public function test_query_envelope_and_failed_audit_completion(): void
    {
        $a = $this->company()['source'];
        $token = $this->requestFor($this->createStaticClient())->bearerToken();
        $v = $this->publish($a);
        $this->app['env'] = 'testing';
        config(['obi.business_enabled' => true]);
        $this->mock(ReadAdapter::class)->shouldReceive('query')->twice()->andReturn([
            'duration_ms' => 1, 'columns' => [['name' => 'state', 'type' => 'VAR_STRING']],
            'rows' => [['private_marker'], [str_repeat('x', 790)]], 'truncated' => false,
        ]);
        $args = ['source_id' => $a, 'context_version' => $v, 'sql' => "SELECT j.state FROM jobs AS j WHERE j.state = 'private_marker'"];
        $call = $this->callPayload();
        $call['params'] = ['name' => 'execute_query', 'arguments' => $args];
        $this->mcp($call, $token)->assertJsonPath('result.structuredContent.rows', [['private_marker']])->assertJsonPath('result.structuredContent.truncated', true);
        $this->assertStringNotContainsString('private_marker', json_encode($this->db->table('obi_business_audit')->get()));
        $this->db->statement("CREATE TRIGGER reject_finish BEFORE UPDATE ON obi_business_audit BEGIN SELECT RAISE(ABORT,'internal_marker'); END");
        $this->postJson('/v1/query', $args, ['Authorization' => 'Bearer '.$token])->assertStatus(500)->assertJsonPath('error.code', 'INTERNAL_ERROR')->assertDontSee('marker');
    }
}
