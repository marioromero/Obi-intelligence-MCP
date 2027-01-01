<?php

namespace Tests\Integration;

use App\Console\Commands\InstallSource;
use App\Query\MariaSession;
use App\Query\ReaderProfile;
use App\Query\Structure;
use PDO;
use PDOException;
use RuntimeException;
use Tests\Feature\OAuthTestCase;

final class AnalyticsProfileTest extends OAuthTestCase
{
    public function test_read_only_column_grants_for_a_wide_definer_view_and_two_schemas(): void
    {
        $socket = getenv('OBI_TEST_SOCKET');
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertMatchesRegularExpression('~^/tmp/obi-ci-[a-zA-Z0-9]{8}/db\.sock$~D', (string) $socket);
        $this->assertSame($socket, realpath($socket));
        $root = new PDO('mysql:unix_socket='.$socket, 'root', '');
        $this->assertSame(1, (int) $root->query('SELECT @@skip_networking')->fetchColumn());

        $this->enableOAuth();
        $this->createPilotUser();
        $dir = $this->makeTempDir('wide');
        $pass = bin2hex(random_bytes(32));
        file_put_contents($dir.'/reader.json', json_encode($pass));
        chmod($dir.'/reader.json', 0600);
        $extra = array_map(fn ($i) => 'attr_'.$i, range(1, 89));
        $columns = [
            'entries' => ['id', 'code', 'status', 'rate', 'analysis', 'local_day', 'received', 'description'],
            'obi_profile_events.entries' => ['id', 'entry_id', 'recorded'],
            'obi_profile_events.v_entries' => ['id', 'code', ...$extra],
        ];
        config([
            'obi.demo_enabled' => false, 'obi.staging.enabled' => false, 'obi.staging.token_hashes' => [],
            'context.directory' => $dir, 'context.web_roots' => [$this->makeTempDir('web')],
            'installation.profile' => 'analytics-mariadb-v2', 'installation.schema' => 'obi_profile_main',
            'installation.user' => 'obi_profile_reader', 'installation.columns' => $columns,
            'installation.json_columns' => ['entries.analysis'],
            'installation.mode' => 'socket', 'installation.socket' => $socket, 'installation.account_host' => 'localhost',
        ]);
        $account = "'obi_profile_reader'@'localhost'";
        $root->exec('CREATE DATABASE obi_profile_main CHARACTER SET utf8mb4');
        $root->exec('CREATE DATABASE obi_profile_events CHARACTER SET utf8mb4');
        $root->exec("CREATE USER $account IDENTIFIED BY '$pass'");
        $root->exec("SET SESSION time_zone='+00:00'");
        $root->exec("CREATE TABLE obi_profile_main.entries (
            id BIGINT UNSIGNED PRIMARY KEY, code VARCHAR(50), status ENUM('open','closed'), rate FLOAT,
            analysis JSON, local_day DATE, received TIMESTAMP(6) NULL, description LONGTEXT, password VARCHAR(100))");
        $root->exec("INSERT INTO obi_profile_main.entries VALUES (
            1,'00042','open',0.25,'{}','2026-04-05','2026-04-05 03:15:00.000123',REPEAT('x',3000),'private_canary')");
        $root->exec('CREATE TABLE obi_profile_events.entries (
            id INT PRIMARY KEY, entry_id BIGINT UNSIGNED NOT NULL, recorded DATETIME(3))');
        $root->exec("INSERT INTO obi_profile_events.entries VALUES (1,1,'2026-04-04 23:15:00.000')");
        $projection = implode(',', array_map(fn ($name) => "id AS $name", $extra));
        $root->exec("CREATE SQL SECURITY DEFINER VIEW obi_profile_events.v_entries AS
            SELECT id,code,$projection,password FROM obi_profile_main.entries");
        foreach ($columns as $name => $fields) {
            $qualified = str_contains($name, '.') ? $name : 'obi_profile_main.'.$name;
            $root->exec('GRANT SELECT ('.implode(',', $fields).") ON $qualified TO $account");
        }
        $session = new MariaSession;
        $id = (new InstallSource)->registerSource($session);
        $profile = ReaderProfile::resolve($id);
        $tables = $session->run($profile, function (PDO $pdo) use ($profile) {
            $live = Structure::inspect($pdo, $profile);
            $values = $pdo->query('SELECT @@session.time_zone, v.code, e.local_day, e.received, a.recorded
                FROM entries e JOIN obi_profile_events.entries a ON e.id=a.entry_id
                JOIN obi_profile_events.v_entries v ON v.id=e.id')->fetchAll(PDO::FETCH_NUM);
            $this->assertSame([['+00:00', '00042', '2026-04-05', '2026-04-05 03:15:00.000123', '2026-04-04 23:15:00.000']], $values);

            return $live;
        });
        $this->assertSame(['table', 'table', 'view'], array_column($tables, 'kind'));
        $this->assertSame(['entries', 'obi_profile_events.entries', 'obi_profile_events.v_entries'], array_column($tables, 'name'));
        $this->assertCount(91, $tables[2]['columns']);
        $this->assertSame("enum('open','closed')", $tables[0]['columns'][2]['physical_type']);
        $this->assertSame('float', $tables[0]['columns'][3]['type']);
        $this->assertSame('json', $tables[0]['columns'][4]['type']);
        $this->assertSame('longtext', $tables[0]['columns'][4]['physical_type']);
        $this->assertSame('timestamp(6)', $tables[0]['columns'][6]['physical_type']);
        $this->assertSame('text', $tables[0]['columns'][7]['type']);
        $json = Structure::candidate($tables, $profile, 'es', 'CLP', 'America/Santiago');
        foreach (['password', 'private_canary', '00042', 'obi_profile_reader', $pass] as $marker) {
            $this->assertTrue(! str_contains($json, $marker));
        }
        $reader = $profile->connect();
        foreach (['SELECT password FROM entries', 'SELECT password FROM obi_profile_events.v_entries',
            'UPDATE entries SET code=code WHERE id=1'] as $sql) {
            try {
                $reader->query($sql);
                $this->fail('Unexpected reader permission.');
            } catch (PDOException $e) {
                $this->assertContains($e->errorInfo[1], [1142, 1143]);
            }
        }
        foreach (['SELECT (password) ON obi_profile_events.v_entries', 'UPDATE (code) ON obi_profile_main.entries'] as $permission) {
            $root->exec("GRANT $permission TO $account");
            try {
                $session->run($profile, fn () => $this->fail('The altered reader reached the operation.'));
            } catch (RuntimeException $e) {
                $this->assertSame(RuntimeException::class, $e::class);
            } finally {
                $root->exec("REVOKE $permission FROM $account");
            }
        }
        $this->assertTrue($session->run($profile, fn () => true));
    }
}
