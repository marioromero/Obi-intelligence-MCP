<?php

namespace Tests\Integration;

use App\Context\Catalog;
use App\Pilot\Retail;
use Illuminate\Support\Facades\DB;
use Offline\Provision;
use PDO;
use Tests\Feature\OAuthTestCase;

final class RetailPilotTest extends OAuthTestCase
{
    private function tool(string $token, string $name, array $args = []): array
    {
        $call = $this->callPayload();
        $call['params'] = ['name' => $name, 'arguments' => (object) $args];
        $response = $this->mcp($call, $token)->assertOk();
        $data = $response->json('result.structuredContent');
        $this->assertSame(isset($data['error']), $response->json('result.isError') ?? false);

        return $data;
    }

    private function both(string $token, array $args, int $status = 200, ?string $code = null): array
    {
        $rest = $this->postJson('/v1/query', $args, ['Authorization' => 'Bearer '.$token])->assertStatus($status)->json();
        $mcp = $this->tool($token, 'execute_query', $args);
        foreach ([$rest, $mcp] as $data) {
            $id = $data['request_id'] ?? $data['error']['request_id'];
            $event = DB::connection('obi_control')->table('obi_business_audit')->where('request_id', $id)->sole();
            $this->assertSame($code ?? 'OK', $event->status);
            if ($code) {
                $this->assertSame($code, $data['error']['code']);
                $this->assertSame(['error'], array_keys($data));
            }
        }
        if (! $code) {
            foreach (['rows', 'columns', 'row_count', 'truncated', 'warnings', 'context_version', 'source_id'] as $field) {
                $this->assertSame($rest[$field], $mcp[$field]);
            }
        }

        return $rest;
    }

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
        foreach (Retail::SHOPS as $shop => $id) {
            $this->createPilotUser($shop.'@example.test');
        }
        $this->artisan('obi:retail-init')->assertSuccessful();
        $this->artisan('obi:retail-init')->assertFailed();
        $this->get('/v1/context', ['Authorization' => 'Bearer '.self::LEGACY_TOKEN])->assertUnauthorized();
        $client = $this->createStaticClient();
        $sql = [
            "SELECT r.period_code, SUM(i.net_clp) AS total FROM receipts AS r JOIN items AS i ON r.id = i.receipt_id WHERE r.state = 'emitido' GROUP BY r.period_code ORDER BY r.period_code ASC",
            "SELECT i.category, SUM(i.net_clp) AS total FROM receipts AS r JOIN items AS i ON r.id = i.receipt_id WHERE r.state = 'emitido' GROUP BY i.category ORDER BY i.category ASC",
            'SELECT r.state, COUNT(*) AS docs, COUNT(r.paid_on) AS paid FROM receipts AS r GROUP BY r.state ORDER BY r.state ASC',
            'SELECT r.id, r.paid_on FROM receipts AS r ORDER BY r.id ASC',
        ];
        foreach (Retail::SHOPS as $shop => $id) {
            $this->app['auth']->guard('web')->logout();
            $this->loginThroughForm($shop.'@example.test')->assertRedirect();
            $token = $this->obtainToken($client)['access_token'];
            $headers = ['Authorization' => 'Bearer '.$token];
            $list = $this->mcp($this->listPayload(), $token)->json('result.tools');
            $this->assertEqualsCanonicalizing(['demo_snapshot', 'get_business_context', 'execute_query'], array_column($list, 'name'));
            $catalog = $this->tool($token, 'get_business_context')['sources'];
            $this->assertSame([$id], array_column($catalog, 'id'));
            $this->get('/v1/context', $headers)->assertJsonPath('sources', $catalog);
            $other = Retail::SHOPS[$shop === 'bruma' ? 'junco' : 'bruma'];
            $this->get('/v1/context?source_id='.$other, $headers)->assertForbidden();
            $this->assertSame('FORBIDDEN', $this->tool($token, 'get_business_context', ['source_id' => $other])['error']['code']);
            $context = $this->tool($token, 'get_business_context', ['source_id' => $id]);
            $version = $context['context_version'];
            $this->get('/v1/context?source_id='.$id, $headers)->assertJsonPath('context_version', $version)->assertJsonPath('metrics.0.name', 'ventas_netas');
            $args = ['source_id' => $id, 'context_version' => $version];
            $months = $this->both($token, $args + ['sql' => $sql[0]]);
            $this->assertFalse($months['truncated']);
            $this->assertSame(['2026-01', '2026-02', '2026-03'], array_column($months['rows'], 0));
            $this->assertSame($shop === 'bruma' ? ['190010', '260010', '390010'] : ['75000', '60000', '90000'], array_column($months['rows'], 1));
            $this->assertSame($shop === 'bruma' ? [['libros', '510012'], ['papeleria', '330018']] : [['libros', '138000'], ['papeleria', '87000']], $this->both($token, $args + ['sql' => $sql[1]])['rows']);
            $this->assertSame([['anulado', '3', '0'], ['borrador', '3', '0'], ['emitido', '6', '3']], $this->both($token, $args + ['sql' => $sql[2]])['rows']);
            $partial = $this->both($token, $args + ['sql' => $sql[3]]);
            $this->assertSame(6, $partial['row_count']);
            $this->assertNull($partial['rows'][1][1]);
            $this->assertTrue($partial['truncated']);
            $this->assertContains('PARTIAL_RESULT_REFINE_QUERY', $partial['warnings']);
            $read = $args + ['sql' => $sql[0]];
            $this->both($token, ['source_id' => $other] + $read, 403, 'FORBIDDEN');
            $this->both($token, ['sql' => 'DELETE FROM receipts'] + $args, 422, 'SQL_DENIED');
            $root->exec("UPDATE obi_lab_$shop.items SET net_clp=7 WHERE id=1");
            $this->both($token, $read, 503, 'SOURCE_UNAVAILABLE');
            (new Catalog)->manage('revoke',$version);
            $this->both($token,$read,409,'CONTEXT_STALE');
            $this->assertSame('CONTEXT_STALE',$this->tool($token,'get_business_context',['source_id' => $id])['error']['code']);
        }
    }
}
