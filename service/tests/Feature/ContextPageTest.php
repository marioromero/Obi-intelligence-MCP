<?php

namespace Tests\Feature;

use App\Context\ContextPage;
use App\Context\Metadata;
use App\Query\QueryPage;
use PHPUnit\Framework\TestCase;
use Throwable;

final class ContextPageTest extends TestCase
{
    private function doc(): array
    {
        $cols = [];
        for ($i = 0; $i < 190; $i++) {
            $cols[] = ['name' => 'value_'.$i, 'type' => 'string', 'physical_type' => 'varchar(255)', 'nullable' => true, 'label' => str_repeat('measured value ', 55)];
        }
        $t = ['name' => 'lab.readings', 'kind' => 'view', 'key' => null, 'definition' => 'One row per measurement', 'label' => 'Lecturas', 'columns' => $cols];
        $topic = ['name' => 'distribution', 'label' => 'Distribución', 'synonyms' => ['lectura'], 'entities' => ['lab.readings'], 'body' => str_repeat('Mediciones por sensor. ', 60),
            'examples' => ['SELECT r.value_1 FROM lab.readings AS r ORDER BY r.value_1']];

        return ['schema' => 2, 'dialect' => 'mariadb', 'timezone' => 'America/Santiago', 'currency' => 'CLP', 'language' => 'es-CL',
            'tables' => [$t], 'relationships' => [], 'topics' => [$topic], 'metrics' => [], 'states' => [['column' => 'lab.readings.value_1', 'code' => 'Lab\\Review\\Medición', 'definition' => 'Clase completa']], 'dates' => [], 'include' => [], 'exclude' => [], 'limitations' => [], 'unverified' => []];
    }

    public function test_wide_view_independent_index_detail_and_rules(): void
    {
        $json = json_encode($this->doc(), JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(Metadata::MAX_BYTES, strlen($json));
        $doc = (array) Metadata::parse($json, ['lab.readings']);
        $index = ContextPage::render($doc, []);
        $this->assertSame(190, $index['items'][0]['column_count']);
        $this->assertArrayNotHasKey('columns', $index['items'][0]);
        $this->assertSame('distribution', $index['items'][1]['name']);
        $offset = 0;
        $columns = [];
        do {
            $page = ContextPage::render($doc, ['entity' => 'lab.readings', 'offset' => $offset]);
            $this->assertLessThan(Metadata::MAX_BYTES, strlen(json_encode($page)));
            foreach ($page['items'] as $part) {
                if ($part['kind'] === 'column') {
                    $columns[] = $part['value']->name;
                }
            }
            $offset = $page['next_offset'];
        } while ($offset !== null);
        $this->assertSame(array_column($doc['tables'][0]->columns, 'name'), $columns);
        $details = ContextPage::render($doc, ['topic' => 'distribution']);
        $this->assertSame('examples', $details['items'][3]['kind']);
        $this->assertStringContainsString('lab.readings', $details['items'][3]['value']);
    }

    public function test_invalid_topics_secret_fields_and_scope_are_denied(): void
    {
        foreach (['password', 'password_hash', 'apiKey', 'auth_token', 'dsn', 'secret', 'private_key', 'credential', 'remember_token'] as $key) {
            $this->assertFalse(Metadata::safeName($key));
        }
        foreach (['phone', 'full_name', 'document', 'address', 'email', 'input_tokens'] as $field) {
            $this->assertTrue(Metadata::safeName($field));
        }
        foreach (['tables.0.columns.3.name' => 'password', 'topics.0.entities.0' => 'other.records', 'topics.0.examples.0' => 'DELETE FROM lab.readings', 'topics.0.examples.1' => 'SELECT p.id FROM hidden AS p', 'tables.0.name' => 'unapproved.readings', 'tables.0.columns.1.type' => 'unsupported'] as $path => $value) {
            $doc = $this->doc();
            data_set($doc, $path, $value);
            try {
                Metadata::parse(json_encode($doc, JSON_THROW_ON_ERROR), ['lab.readings']);
            } catch (Throwable) {
                $this->addToAssertionCount(1);

                continue;
            }
            $this->fail($path);
        }
    }

    public function test_large_unicode_column_and_prefix_collision_are_still_browsable(): void
    {
        $input = $this->doc();
        $input['tables'][0]['columns'][0]['physical_type'] = "enum('".str_repeat('ó', 8100)."')";
        $input['tables'][0]['columns'][0]['type'] = 'enum';
        $input['tables'][0]['columns'][0]['label'] = str_repeat('ú', 4000);
        $input['tables'][] = ['name' => 'lab', 'columns' => [$input['tables'][0]['columns'][1]]] + $input['tables'][0];
        $doc = (array) Metadata::parse(json_encode($input, JSON_THROW_ON_ERROR), ['lab.readings', 'lab']);
        $page = ContextPage::render($doc, ['entity' => 'lab.readings']);
        $this->assertSame(1, $page['next_offset']);
        $chunk = ContextPage::render($doc, ['entity' => 'lab.readings', 'offset' => 1]);
        $this->assertSame('value_0', $chunk['items'][0]['value']->name);
        $this->assertLessThan(Metadata::MAX_BYTES, strlen(json_encode($chunk)));
        $other = ContextPage::render($doc, ['entity' => 'lab']);
        $this->assertNotContains('states', array_column($other['items'], 'kind'));
    }

    public function test_sql_offset_without_order_is_denied(): void
    {
        $this->expectExceptionMessage('SQL_DENIED');
        QueryPage::limit(['', [], 10, 3, false], 0, 100);
    }

    public function test_paging_respects_sql_limit_and_start(): void
    {
        $plan = ['', [], 125, 12, true];
        $this->assertSame([' LIMIT 101 OFFSET 12', true], QueryPage::limit($plan, 0, 100));
        $this->assertSame([' LIMIT 25 OFFSET 112', true], QueryPage::limit($plan, 100, 100));
        $this->assertSame([' LIMIT 15 OFFSET 122', true], QueryPage::limit($plan, 110, 100));
        $this->assertSame([' LIMIT 0 OFFSET 137', true], QueryPage::limit($plan, 125, 100));
        $this->expectExceptionMessage('SQL_DENIED');
        QueryPage::limit(['', [], null, 0, false], 100, 100);
    }
}
