<?php

namespace Tests\Feature;

use App\Business\BusinessService;
use App\Pilot\Retail;
use App\Support\OAuthMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RetailScenarios;

final class MemoryPilotTest extends OAuthTestCase
{
    use RetailScenarios;

    private function enableMemory(): void
    {
        $this->enableOAuth();
        $dir = $this->makeTempDir('retail');
        config(['obi.retail_pilot' => 'retail-memory-v1', 'obi.retail_socket' => null,
            'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'registry.endpoints' => [], 'context.directory' => $dir,
            'context.web_roots' => [$this->makeTempDir('site')], 'readers.profiles' => []]);
        $this->assertTrue(BusinessService::enabled());
    }

    public function test_shared_host_without_database_credentials(): void
    {
        $this->enableMemory();
        $dir = config('context.directory');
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

    public function test_existing_oauth_reader_requires_private_pin_and_bruma_membership(): void
    {
        $this->enableMemory();
        config(['obi.demo_enabled' => false]);
        foreach (Retail::SHOPS as $shop => $id) {
            $this->createPilotUser($shop.'@example.test');
        }
        $this->artisan('obi:retail-init')->assertSuccessful();
        $user = $this->createPilotUser();
        $client = $this->createStaticClient();
        $this->loginThroughForm()->assertRedirect();
        $token = $this->obtainToken($client)['access_token'];
        $headers = ['Authorization' => 'Bearer '.$token];
        $list = $this->mcp($this->listPayload(), $token)->assertOk()->json('result.tools');
        $this->assertEqualsCanonicalizing(['get_business_context', 'execute_query'], array_column($list, 'name'));
        $db = DB::connection('obi_control');
        $principal = (string) Str::uuid();
        $bruma = Retail::SHOPS['bruma'];
        $junco = Retail::SHOPS['junco'];
        $tenant = fn (string $id) => $db->table('obi_sources')->where('id', $id)->sole()->tenant_id;
        $denied = function () use ($token, $headers) {
            $this->get('/v1/context', $headers)->assertForbidden();
            $this->assertSame('FORBIDDEN', $this->tool($token, 'get_business_context')['error']['code']);
        };
        config(['obi.retail_bruma_principal' => $principal]);
        $denied();
        $db->table('obi_principals')->insert(['id' => $principal, 'issuer' => OAuthMode::issuer(), 'subject' => $user->id, 'active' => true]);
        $denied();
        $db->table('obi_memberships')->insert(['id' => (string) Str::uuid(), 'principal_id' => $principal, 'tenant_id' => $tenant($bruma), 'role' => 'reader', 'active' => true]);
        foreach ([null, '', true, (string) Str::uuid()] as $wrong) {
            config(['obi.retail_bruma_principal' => $wrong]);
            $denied();
        }
        config(['obi.retail_bruma_principal' => $principal]);
        $catalog = $this->tool($token, 'get_business_context')['sources'];
        $this->assertSame([$bruma], array_column($catalog, 'id'));
        $this->get('/v1/context', $headers)->assertJsonPath('sources', $catalog);
        $this->assertSame('FORBIDDEN', $this->tool($token, 'get_business_context', ['source_id' => $junco])['error']['code']);
        $context = $this->tool($token, 'get_business_context', ['source_id' => $bruma]);
        $args = ['source_id' => $bruma, 'context_version' => $context['context_version']];
        $sql = "SELECT r.period_code, SUM(i.net_clp) AS total FROM receipts AS r JOIN items AS i ON r.id = i.receipt_id WHERE r.state = 'emitido' GROUP BY r.period_code ORDER BY r.period_code ASC";
        $this->assertSame(['190010', '260010', '390010'], array_column($this->both($token, $args + ['sql' => $sql])['rows'], 1));
        $this->both($token, $args + ['sql' => 'DELETE FROM receipts'], 422, 'SQL_DENIED');
        $this->both($token, ['source_id' => $junco, 'sql' => $sql] + $args, 403, 'FORBIDDEN');
        $this->postJson('/v1/query', $args + ['sql' => $sql, 'subject' => $user->id], $headers)->assertStatus(422);
        $link = $db->table('obi_memberships')->where('principal_id', $principal);
        $link->update(['tenant_id' => $tenant($junco)]);
        $denied();
        $link->update(['tenant_id' => $tenant($bruma), 'active' => false]);
        $denied();
    }
}
