<?php

namespace Tests\Feature;

use App\Business\BusinessService;
use App\Context\Metadata;
use App\Pilot\Retail;

final class RetailTest extends OAuthTestCase
{
    public function test_reference_by_document_without_sql(): void
    {
        Metadata::parse(Retail::document(), array_keys(Retail::COLUMNS));
        foreach (['bruma' => [[190010, 260010, 390010], [510012, 330018]], 'junco' => [[75000, 60000, 90000], [138000, 87000]]] as $shop => [$monthly,$categories]) {
            $rows = Retail::rows($shop);
            $totals = $families = [];
            $this->assertCount(12, $rows['receipts']);
            $this->assertCount(24, $rows['items']);
            foreach ($rows['receipts'] as [$id,$period,$state]) {
                if ($state !== 'emitido') {
                    continue;
                }
                foreach ($rows['items'] as [,$ref,$family,$net]) {
                    if ($ref === $id) {
                        $totals[$period] = ($totals[$period] ?? 0) + (int) $net;
                        $families[$family] = ($families[$family] ?? 0) + (int) $net;
                    }
                }
            }
            $this->assertSame($monthly, array_values($totals));
            $this->assertSame($categories, array_values($families));
        }
    }

    public function test_isolated_mode_requires_all_switches_and_never_production(): void
    {
        $this->enableOAuth();
        $this->assertFalse(BusinessService::enabled());
        config(['obi.retail_pilot' => 'retail-v1', 'obi.retail_socket' => '/tmp/fixture/db.sock',
            'registry.endpoints' => ['retail' => ['mode' => 'socket', 'path' => '/tmp/fixture/db.sock']],
            'readers.profiles' => array_fill_keys(array_values(Retail::SHOPS), []),
            'obi.staging.enabled' => false, 'obi.staging.token_hashes' => []]);
        $this->assertTrue(BusinessService::enabled());
        foreach (['app.debug' => true, 'obi.staging.enabled' => true, 'obi.staging.token_hashes' => ['x'], 'obi.oauth.enabled' => false,
            'obi.retail_pilot' => null, 'app.url' => 'https://other.test', 'registry.endpoints' => [], 'readers.profiles' => []] as $key => $value) {
            $before = config($key);
            config([$key => $value]);
            $this->assertFalse(BusinessService::enabled());
            config([$key => $before]);
        }
        $this->app['env'] = 'production';
        $this->assertFalse(BusinessService::enabled());
        $this->get('/v1/context')->assertNotFound();
    }
}
