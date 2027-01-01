<?php

namespace Tests\Feature;

use App\Query\ColumnGrants;
use App\Query\ReaderProfile;
use App\Query\Structure;
use App\Registry\Installation;
use App\Registry\SourceConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;

final class AnalyticsReaderProfileTest extends OAuthTestCase
{
    private string $directory;

    private function source(array $columns): array
    {
        $this->enableOAuth();
        $this->directory = $this->makeTempDir('inspector');
        file_put_contents($this->directory.'/reader.json', json_encode(bin2hex(random_bytes(32))));
        chmod($this->directory.'/reader.json', 0600);
        config([
            'obi.demo_enabled' => false, 'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'context.directory' => $this->directory, 'context.web_roots' => [$this->makeTempDir('web')],
            'installation.profile' => 'analytics-mariadb-v2', 'installation.schema' => 'ledger',
            'installation.user' => 'reviewer', 'installation.account_host' => 'localhost',
            'installation.columns' => $columns, 'installation.columns_file' => null,
            'installation.mode' => 'socket', 'installation.socket' => '/tmp/fixture.sock',
        ]);
        $tenant = (string) Str::uuid();
        $source = [
            'id' => (string) Str::uuid(), 'active' => true, 'tenant_id' => $tenant,
            'code' => 'company', 'driver' => 'mariadb', 'dialect' => 'mariadb',
            'endpoint_ref' => 'installation', 'credential_ref' => 'reader',
            'policy' => ['version' => 1, 'allowlist' => array_keys($columns), 'rows' => 500, 'seconds' => 3, 'bytes' => 524288],
        ];
        $db = DB::connection('obi_control');
        $db->table('obi_tenants')->insert(['id' => $tenant, 'active' => true]);
        $db->table('obi_sources')->insert(['policy' => json_encode($source['policy'])] + $source);

        return $source;
    }

    private function denied(callable $attempt): void
    {
        try {
            $attempt();
        } catch (RuntimeException|InvalidArgumentException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected a fail-closed reader.');
    }

    public function test_explicit_staging_profile_and_private_columns_file(): void
    {
        $columns = ['entries' => ['id'], 'calendar.entries' => ['id', 'event_on']];
        $source = $this->source($columns);
        $this->assertTrue(Installation::analytics());
        $profile = ReaderProfile::resolve($source['id']);
        $this->assertSame(['ledger', 'entries'], $profile->relation('entries'));
        $this->assertSame(['calendar', 'entries'], $profile->relation('calendar.entries'));
        $file = $this->directory.'/columns.json';
        file_put_contents($file, json_encode($columns));
        chmod($file, 0600);
        config(['installation.columns_file' => 'columns.json']);
        $this->denied(fn () => Installation::columns());
        config(['installation.columns' => []]);
        $this->assertSame($profile->binding, ReaderProfile::resolve($source['id'])->binding);
        chmod($file, 0644);
        $this->denied(fn () => Installation::columns());
        chmod($file, 0600);
        file_put_contents($file, '{"entries":["id"],"entries":["code"]}');
        $this->denied(fn () => Installation::columns());
        config(['installation.columns' => $columns, 'installation.columns_file' => null]);
        foreach (['app.debug' => true, 'obi.oauth.enabled' => false, 'obi.demo_enabled' => true,
            'obi.staging.enabled' => true, 'obi.retail_pilot' => 'retail-memory-v1'] as $key => $value) {
            $old = config($key);
            config([$key => $value]);
            $this->assertFalse(Installation::analytics());
            config([$key => $old]);
        }
        config(['installation.profile' => 'synthetic-mariadb-v1']);
        $this->assertFalse(Installation::analytics());
        $this->denied(fn () => SourceConfig::check($source));
        config(['installation.profile' => 'analytics-mariadb-v2']);
        $this->app['env'] = 'production';
        $this->assertFalse(Installation::enabled());
        $this->assertFalse(Installation::analytics());
    }

    public function test_relation_identity_column_limits_and_technical_secrets(): void
    {
        $source = $this->source(['entries' => ['id']]);
        foreach ([['entries', 'ledger.entries'], ['entries', 'ENTRIES'], ['x.y.z'], ['a..b'], ['.entries'],
            ['mysql.user'], ['SYS.tables'], ['information_schema.columns'], ['performance_schema.events'],
            ['entries.*'], ['x.token_store'], ['ledger.entries WHERE 1']] as $list) {
            $invalid = $source;
            $invalid['policy']['allowlist'] = $list;
            $this->denied(fn () => SourceConfig::check($invalid));
        }
        foreach ([['id', 'ID'], ['id', 'password'], ['login_token'], ['secret'], ['apiKey'], ['dsn'],
            ['passwordHash'], ['private_key'], ['credential_ref'], ['name,code'], [], array_fill(0, 4097, 'id')] as $fields) {
            config(['installation.columns' => ['entries' => $fields]]);
            $this->denied(fn () => ReaderProfile::resolve($source['id']));
        }
        config(['installation.columns' => ['entries' => ['id', 'customer_name', 'dni', 'email', 'phone', 'address']]]);
        $profile = ReaderProfile::resolve($source['id']);
        $this->assertCount(6, $profile->columns['entries']);
        config(['installation.profile' => 'synthetic-mariadb-v1']);
        $this->assertNotSame($profile->binding, ReaderProfile::resolve($source['id'])->binding);
        config(['installation.columns' => ['entries' => array_map(fn ($n) => 'f'.$n, range(1, 65))]]);
        $this->denied(fn () => ReaderProfile::resolve($source['id']));
    }

    public function test_grants_are_exact_across_homonymous_relations(): void
    {
        $profile = ReaderProfile::resolve($this->source(['entries' => ['id'], 'calendar.entries' => ['id', 'event_on']])['id']);
        $account = 'reviewer@localhost';
        $usage = "GRANT USAGE ON *.* TO $account";
        $first = "GRANT SELECT (id) ON ledger.entries TO $account";
        $second = "GRANT SELECT (\x60event_on\x60, \x60id\x60) ON \x60calendar\x60.\x60entries\x60 TO \x60reviewer\x60@\x60localhost\x60";
        ColumnGrants::verify($profile, [$second, $usage, $first]);
        foreach ([[$first, $second], [$usage, $first], [$usage, $first, $first],
            [$usage, $first, str_replace('calendar', 'archive', $second)],
            [$usage, $first, str_replace('event_on', 'password', $second)],
            [$usage, $first, str_replace('reviewer', 'other', $second)],
            [$usage, $second, str_replace('(id)', '(id, password)', $first)],
            [$usage, $first, $second, "GRANT SELECT ON ledger.entries TO $account"],
            [$usage, $first, $second, "GRANT UPDATE (id) ON ledger.entries TO $account"],
            [$usage, $first, $second, "GRANT FILE ON *.* TO $account"],
            [$usage, $first, $second, "GRANT SELECT (id) ON other.entries TO $account"],
            [$usage, $first, $second.' WITH GRANT OPTION']] as $grants) {
            $this->denied(fn () => ColumnGrants::verify($profile, $grants));
        }
    }

    public function test_schema_mode_is_explicit_and_changes_the_context_binding(): void
    {
        $id = $this->source(['entries' => ['id']])['id'];
        $default = ReaderProfile::resolve($id);
        $this->assertSame('columns', $default->grantMode);
        $this->assertArrayNotHasKey('grant_mode', Installation::profile($id));
        config(['installation.grant_mode' => 'columns']);
        $this->assertSame($default->binding, ReaderProfile::resolve($id)->binding);
        config(['installation.grant_mode' => 'schema']);
        $profile = ReaderProfile::resolve($id);
        $this->assertSame('schema', $profile->grantMode);
        $this->assertNotSame($default->binding, $profile->binding);

        $usage = 'GRANT USAGE ON *.* TO reviewer@localhost';
        $schema = 'GRANT SELECT ON ledger.* TO reviewer@localhost';
        $column = 'GRANT SELECT (id) ON ledger.entries TO reviewer@localhost';
        ColumnGrants::verify($profile, [$usage, $schema]);
        $this->denied(fn () => ColumnGrants::verify($profile, [$usage, $column]));
        $this->denied(fn () => ColumnGrants::verify($default, [$usage, $schema]));
        config(['installation.profile' => 'synthetic-mariadb-v1']);
        $this->denied(fn () => ReaderProfile::resolve($id));
        config(['installation.profile' => 'analytics-mariadb-v2']);
        foreach (['', 'SCHEMA', ' schema', 'auto', 'table', false, 1, null] as $invalid) {
            config(['installation.grant_mode' => $invalid]);
            $this->denied(fn () => ReaderProfile::resolve($id));
        }
    }

    public function test_schema_mode_requires_the_default_database_in_the_projection(): void
    {
        $id = $this->source(['calendar.entries' => ['id']])['id'];
        $this->assertSame(['calendar'], ReaderProfile::resolve($id)->schemas());
        config(['installation.grant_mode' => 'schema']);
        $this->denied(fn () => ReaderProfile::resolve($id));
        config(['installation.schema' => 'calendar']);
        $profile = ReaderProfile::resolve($id);
        $this->assertSame(['calendar'], $profile->schemas());
        ColumnGrants::verify($profile, ['GRANT USAGE ON *.* TO reviewer@localhost', 'GRANT SELECT ON calendar.* TO reviewer@localhost']);
    }

    public function test_schema_grants_are_exact_including_quoted_patterns_and_account(): void
    {
        $id = $this->source(['entries' => ['id'], 'cp_work_log.events' => ['id'], 'cp_work_log.links' => ['id']])['id'];
        config(['installation.grant_mode' => 'schema']);
        $profile = ReaderProfile::resolve($id);
        $this->assertEqualsCanonicalizing(['ledger', 'cp_work_log'], $profile->schemas());
        $account = "\x60reviewer\x60@\x60localhost\x60";
        $usage = "GRANT USAGE ON *.* TO $account";
        $first = "GRANT SELECT ON \x60ledger\x60.* TO $account";
        $second = "GRANT SELECT ON \x60cp\\_work\\_log\x60.* TO $account";
        ColumnGrants::verify($profile, [$second, $usage, $first]);
        foreach (['cp_work_log', 'cp\\_work_log', 'cp\\\\_work\\_log', 'cp\\_work\\_log%', 'cp%log',
            'cp\\_work\\_log2', 'Cp\\_work\\_log', 'cp\\_work\\_log.*', 'other'] as $invalid) {
            $line = "GRANT SELECT ON \x60$invalid\x60.* TO $account";
            $this->denied(fn () => ColumnGrants::verify($profile, [$usage, $first, $line]));
        }
        foreach ([[$first, $second], [$usage, $first], [$usage, $first, $first],
            [$usage, $usage, $first, $second], [$usage, $first, $second, $second],
            [$usage, $first, $second.' WITH GRANT OPTION'],
            [$usage.' WITH GRANT OPTION', $first, $second],
            [$usage.' REQUIRE SSL', $first, $second],
            [$usage, $first, str_replace('reviewer', 'other', $second)],
            [$usage, $first, str_replace('localhost', '%', $second)],
            [str_replace('localhost', '127.0.0.1', $usage), $first, $second],
            [$usage, $first, str_replace('SELECT', 'SELECT, INSERT', $second)]] as $grants) {
            $this->denied(fn () => ColumnGrants::verify($profile, $grants));
        }
        foreach (['SELECT ON *.*', 'SELECT ON archive.*', 'SELECT ON ledger.entries',
            'SELECT (id) ON ledger.entries', 'UPDATE ON ledger.*', 'FILE ON *.*', 'analyst'] as $extra) {
            $this->denied(fn () => ColumnGrants::verify($profile, [$usage, $first, $second, "GRANT $extra TO $account"]));
        }
    }

    private function metadata(array $params, array $rows): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->expects($this->once())->method('execute')->with($params)->willReturn(true);
        $stmt->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);
        $stmt->expects($this->once())->method('closeCursor')->willReturn(true);

        return $stmt;
    }

    public function test_structural_export_preserves_physical_types_and_wide_view(): void
    {
        $rows = [];
        $definitions = [
            ['id', 'bigint', 'bigint(20) unsigned', 'integer'], ['code', 'varchar', 'varchar(5000)', 'string'],
            ['state', 'enum', "enum('trámite','cerrado')", 'enum'], ['rate', 'float', 'float', 'float'],
            ['amount', 'decimal', 'decimal(30,5)', 'decimal'], ['stamp', 'timestamp', 'timestamp(6)', 'timestamp'],
            ['day', 'date', 'date', 'date'], ['local_time', 'datetime', 'datetime(3)', 'datetime'],
            ['duration', 'time', 'time(2)', 'time'], ['history', 'longtext', 'longtext', 'json'],
            ['note', 'longtext', 'longtext', 'text'], ['flag', 'bit', 'bit(1)', 'boolean'],
        ];
        for ($i = count($definitions); $i < 91; $i++) {
            $definitions[] = ['value_'.$i, 'int', 'int(11)', 'integer'];
        }
        foreach ($definitions as [$name, $type, $physical, $semantic]) {
            $rows[] = ['calendar', 'entries', 'VIEW', $name, $type, $physical, 'YES', $semantic === 'json' ? '1' : '0'];
        }
        $source = $this->source(['entries' => ['id'], 'calendar.entries' => array_column($definitions, 0)]);
        $profile = ReaderProfile::resolve($source['id']);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(2))->method('prepare')->with($this->stringContains('information_schema.COLUMNS'))
            ->willReturnOnConsecutiveCalls(
                $this->metadata(['ledger', 'entries'], [['ledger', 'entries', 'BASE TABLE', 'id', 'int', 'int(11)', 'NO', '0']]),
                $this->metadata(['calendar', 'entries'], array_reverse($rows))
            );
        $tables = Structure::inspect($pdo, $profile);
        $json = Structure::candidate($tables, $profile, 'es', 'CLP', 'America/Santiago');
        $doc = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $doc['schema']);
        $this->assertSame([], $doc['topics']);
        $this->assertSame('America/Santiago', $doc['timezone']);
        $this->assertSame(['table', 'view'], array_column($doc['tables'], 'kind'));
        $this->assertFalse($tables[0]['columns'][0]['nullable']);
        $this->assertSame(array_column($definitions, 3), array_column($tables[1]['columns'], 'type'));
        $this->assertSame(array_column($definitions, 2), array_column($tables[1]['columns'], 'physical_type'));
        $this->assertStringNotContainsString('reviewer', $json);
    }

    public function test_unexpected_live_metadata_is_rejected(): void
    {
        $profile = ReaderProfile::resolve($this->source(['entries' => ['id']])['id']);
        $row = ['ledger', 'entries', 'VIEW', 'id', 'int', 'int(11)', 'NO', '0'];
        foreach ([[], [$row, $row], [[0 => 'wrong'] + $row], [[2 => 'SEQUENCE'] + $row],
            [[3 => 'password'] + $row], [[4 => 'blob'] + $row], [[6 => 'UNKNOWN'] + $row]] as $rows) {
            $pdo = $this->createMock(PDO::class);
            $pdo->expects($this->once())->method('prepare')->willReturn($this->metadata(['ledger', 'entries'], $rows));
            $this->denied(fn () => Structure::inspect($pdo, $profile));
        }
    }

    public function test_declared_json_must_reference_an_authorized_text_field(): void
    {
        $source = $this->source(['calendar.entries' => ['history']]);
        $raw = ReaderProfile::resolve($source['id']);
        foreach ([['calendar.entries.password'], ['entries.history'], ['calendar.entries.history', 'calendar.entries.history']] as $invalid) {
            config(['installation.json_columns' => $invalid]);
            $this->denied(fn () => ReaderProfile::resolve($source['id']));
        }
        config(['installation.json_columns' => ['calendar.entries.history']]);
        $profile = ReaderProfile::resolve($source['id']);
        $this->assertNotSame($raw->binding, $profile->binding);
        $row = ['calendar', 'entries', 'VIEW', 'history', 'longtext', 'longtext', 'YES', '0'];
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(2))->method('prepare')->willReturnOnConsecutiveCalls(
            $this->metadata(['calendar', 'entries'], [$row]),
            $this->metadata(['calendar', 'entries'], [[4 => 'date', 5 => 'date'] + $row])
        );
        $field = Structure::inspect($pdo, $profile)[0]['columns'][0];
        $this->assertSame('json', $field['type']);
        $this->assertSame('longtext', $field['physical_type']);
        $this->denied(fn () => Structure::inspect($pdo, $profile));
    }
}
