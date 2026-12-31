<?php

namespace Tests\Feature;

use App\Context\BusinessContext;
use App\Context\Section;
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
        config(['context.directory' => $this->dir, 'registry.endpoints' => ['fixture' => ['mode' => 'loopback', 'host' => '127.0.0.1', 'port' => 3306]]]);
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
            ['tables.0.name', 'hidden'], ['tables.0.key', 'unknown'], ['tables.0.columns.0.name', '*'],
            ['tables.0.columns.1.name', 'id'], ['tables.1.name', 'jobs'], ['tables.0.columns.0.nullable', true],
            ['tables.0.columns.1.type', 'unknown'], ['tables.0.columns.0.sample', 'private_marker'],
            ['tables.0.columns.0.name', 'password'], ['metrics.0.columns', ['parts.hidden']],
            ['metrics.0.formula', 'SELECT cost FROM parts'], ['metrics.0.formula', 'mysql:host=private_marker'],
            ['metrics.0.formula', 'db.example.test'], ['relationships.0.from', 'hidden.id'],
            ['relationships.0.to', 'jobs.state'], ['relationships.0.cardinality', 'many-to-many'],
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
        config(['context.web_roots' => []]);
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
}
