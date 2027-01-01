<?php

namespace Tests\Feature;

use App\Query\AnalyticGuard;
use App\Query\SelectGuard;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AnalyticGuardTest extends TestCase
{
    private function table(string $name, array $columns): object
    {
        return (object) ['name' => $name, 'columns' => array_map(fn ($name) => (object) ['name' => $name], $columns)];
    }

    private function tables(): array
    {
        return [
            $this->table('work.jobs', ['id', 'person_id', 'state', 'opened', 'cost', 'note']),
            $this->table('address.people', ['id', 'name', 'city']),
            $this->table('events', ['job_id', 'occurred', 'kind']),
        ];
    }

    public function test_qualified_joins_aggregates_and_bound_strings(): void
    {
        $statement = <<<'SQL'
            SELECT DATE_FORMAT(j.opened, '%Y-%m') AS cohort,
                   COUNT(DISTINCT CASE WHEN j.cost > 0 THEN j.id ELSE NULL END) AS jobs,
                   ROUND(SUM(j.cost) / NULLIF(COUNT(DISTINCT p.id), 0), 2) AS ratio
            FROM work.jobs j LEFT OUTER JOIN address.people AS p
              ON p.id = j.person_id AND (p.city IN ('Curicó', 'Ñuñoa') OR p.city IS NULL)
            WHERE NOT (j.opened BETWEEN '2025-01-01' AND '2025-01-31')
              AND LOWER(COALESCE(p.name, '')) NOT LIKE '%test%'
              AND j.state = 'Sample\Workflow\Ready'
            GROUP BY DATE_FORMAT(j.opened, '%Y-%m') HAVING jobs > 0
            ORDER BY jobs DESC, cohort LIMIT 125 OFFSET 37
            SQL;
        [$sql, $args, $limit, $offset, $ordered] = SelectGuard::compile($statement, $this->tables(), true);
        $this->assertSame([125, 37, true], [$limit, $offset, $ordered]);
        $this->assertStringNotContainsString('LIMIT', $sql);
        $this->assertStringNotContainsString('Curicó', $sql);
        $this->assertStringContainsString('COUNT(DISTINCT CASE', $sql);
        $this->assertStringContainsString('LEFT JOIN '.chr(96).'address'.chr(96).'.'.chr(96).'people'.chr(96), $sql);
        $this->assertStringContainsString('GROUP BY 1 HAVING ', $sql);
        $this->assertStringContainsString('ORDER BY 2 DESC, 1', $sql);
        $this->assertSame(['%Y-%m', 'Curicó', 'Ñuñoa', '2025-01-01', '2025-01-31', '', '%test%', 'Sample\Workflow\Ready'], $args);
        $this->assertSame(count($args), substr_count($sql, '?'));
    }

    public function test_compiled_query_runs_on_synthetic_relations_and_keeps_grain(): void
    {
        // Exercise the portable subset locally. CI also tests native MariaDB.
        $db = new PDO('sqlite::memory:');
        $db->exec("ATTACH DATABASE ':memory:' AS work");
        $db->exec("ATTACH DATABASE ':memory:' AS address");
        $db->exec('CREATE TABLE work.jobs (id INT, person_id INT, state TEXT, opened TEXT, cost INT, note TEXT, omitted TEXT)');
        $db->exec('CREATE TABLE address.people (id INT, name TEXT, city TEXT)');
        $db->exec('CREATE TABLE events (job_id INT, occurred INT, kind TEXT)');
        $db->exec("INSERT INTO work.jobs VALUES (1,1,'open','2025-01-01',40,NULL,NULL),(2,1,'done','2025-01-02',10,NULL,NULL),(3,2,'open','2025-01-05',90,NULL,NULL)");
        $db->exec("INSERT INTO address.people VALUES (1,'Zoë O''Neil','Linares'),(2,'Synthetic Test','Talca')");
        $db->exec("INSERT INTO events VALUES (1,1,'other'),(1,2,'ok'),(2,2,'ok'),(3,2,'ok')");
        $statement = <<<'SQL'
            WITH ranked AS (
                SELECT e.*, ROW_NUMBER() OVER (PARTITION BY e.job_id ORDER BY e.occurred DESC) rn
                FROM events e
            ), eligible AS (
                SELECT j.*, p.name FROM work.jobs j
                JOIN address.people p ON j.person_id=p.id
                WHERE p.name = 'Zoë O''Neil' AND NOT EXISTS (
                    SELECT 1 FROM address.people b WHERE b.id=j.person_id AND LOWER(b.name) LIKE '%test%')
            )
            SELECT a.id, a.name, a.cost, r.kind
            FROM eligible a JOIN ranked r ON r.job_id=a.id AND r.rn=1
            WHERE r.kind IN ('ok','review')
            UNION ALL SELECT id, 'other', cost, NULL FROM work.jobs WHERE id=3
            ORDER BY id
            SQL;
        [$sql, $values] = AnalyticGuard::compile($statement, $this->tables());
        $this->assertStringNotContainsString('omitted', $sql);
        $this->assertSame(["Zoë O'Neil", '%test%', 'ok', 'review', 'other'], $values);
        $stmt = $db->prepare($sql);
        $stmt->execute($values);
        $this->assertSame([[1, "Zoë O'Neil", 40, 'ok'], [2, "Zoë O'Neil", 10, 'ok'], [3, 'other', 90, null]], $stmt->fetchAll(PDO::FETCH_NUM));
    }

    public function test_pagination_belongs_to_the_outer_query_only(): void
    {
        $sql = <<<'SQL'
            SELECT 'outer' AS tag, j.id, (SELECT MAX(e.occurred) FROM events e WHERE e.job_id=j.id) AS recent
            FROM (SELECT id FROM jobs WHERE state='inner' ORDER BY opened DESC LIMIT 7,10) j
            WHERE j.id IN (SELECT job_id FROM events WHERE kind='call')
            LIMIT 300, 25
            SQL;
        [$safe, $args, $limit, $offset, $ordered] = AnalyticGuard::compile($sql, $this->tables());
        $this->assertSame(['outer', 'inner', 'call'], $args);
        $this->assertSame([25, 300, false], [$limit, $offset, $ordered]);
        $this->assertSame(1, substr_count($safe, 'LIMIT'));
        $this->assertStringContainsString('LIMIT 10 OFFSET 7', $safe);
    }

    public function test_text_is_data_including_quotes_emoji_backslashes_and_sql_words(): void
    {
        $input = <<<'SQL'
            SELECT '/* note */; -- # DELETE ? @x 😃 O''Connor' AS msg, 'tail\' AS path
            FROM jobs WHERE state = '0007' AND note LIKE '30!%' ESCAPE '!'
            SQL;
        [$sql, $args] = AnalyticGuard::compile($input, $this->tables());
        $this->assertSame(["/* note */; -- # DELETE ? @x 😃 O'Connor", 'tail\\', '0007', '30!%', '!'], $args);
        $this->assertStringNotContainsString('DELETE', $sql);
        $this->assertSame(5, substr_count($sql, '?'));
    }

    public function test_computations_and_window_frames_are_reconstructed(): void
    {
        $statement = <<<'SQL'
            SELECT CAST(IFNULL(j.cost, 0) AS DECIMAL(18, 2)) AS price,
                   CONVERT(j.id, UNSIGNED) AS code, SUBSTRING_INDEX(j.state, '\', -1) AS stage,
                   JSON_UNQUOTE(JSON_EXTRACT(j.note, '$.details[0].text')) AS summary,
                   EXTRACT(YEAR FROM j.opened) AS yr,
                   TIMESTAMPDIFF(DAY, j.opened, DATE_ADD(CURDATE(), INTERVAL 10 DAY)) AS age,
                   SUM(j.cost) OVER (PARTITION BY j.person_id ORDER BY j.opened, j.id
                       ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS running,
                   LAG(j.cost, 1) OVER (PARTITION BY j.person_id ORDER BY j.id) AS previous_cost
            FROM work.jobs j WHERE j.opened >= CURRENT_DATE - INTERVAL 3 MONTH
            SQL;
        [$sql, $args, $limit, $offset, $ordered] = AnalyticGuard::compile($statement, $this->tables());
        $this->assertSame([null, 0, false], [$limit, $offset, $ordered]);
        $this->assertSame(['\\', '$.details[0].text'], $args);
        foreach (['DECIMAL(18, 2)', 'JSON_EXTRACT(', 'EXTRACT(YEAR FROM ', 'TIMESTAMPDIFF(DAY, ', 'ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW', 'INTERVAL 3 MONTH'] as $fragment) {
            $this->assertStringContainsString($fragment, $sql);
        }
    }

    public function test_expands_only_scoped_columns_on_wide_views_and_many_joins(): void
    {
        $tables = [...$this->tables(), $this->table('work.detail', array_map(fn ($i) => 'field_'.$i, range(1, 91)))];
        [$sql] = AnalyticGuard::compile('SELECT d.* FROM work.detail d', $tables);
        $this->assertSame(91, substr_count($sql, ' AS ') - 1);
        $this->assertStringNotContainsString('*', $sql);
        [$sql] = AnalyticGuard::compile('SELECT work.jobs.id FROM work.jobs LEFT JOIN events a ON jobs.id=a.job_id LEFT JOIN events b ON a.job_id=b.job_id RIGHT JOIN events c ON b.job_id=c.job_id JOIN events d ON c.job_id=d.job_id', $tables);
        $this->assertSame(4, substr_count($sql, ' JOIN '));
        $this->assertStringContainsString('RIGHT JOIN', $sql);
    }

    public function test_read_boundary_applies_at_every_depth(): void
    {
        $base = 'SELECT id FROM jobs';
        $bad = [
            '', 'SELECT 1', 'UPDATE jobs SET cost=1', 'DELETE FROM jobs', 'EXPLAIN SELECT id FROM jobs',
            $base.'; SELECT id FROM jobs', $base.';', $base.' # comment', $base.' -- x', $base.' /*+ hint */',
            'SELECT /*!40101 SQL_NO_CACHE */ id FROM jobs', $base.' INTO OUTFILE 1', $base.' INTO DUMPFILE 1',
            $base.' FOR UPDATE', $base.' LOCK IN SHARE MODE', $base.' PROCEDURE ANALYSE()',
            $base.' WHERE @v := 1', 'SELECT @@version FROM jobs', 'SELECT SLEEP(1) FROM jobs',
            'SELECT LAST_INSERT_ID(0) FROM jobs', 'SELECT GET_LOCK(state,0) FROM jobs',
            'SELECT LOAD_FILE(note) FROM jobs', 'SELECT DATABASE() FROM jobs', 'SELECT custom_fn(id) FROM jobs',
            'SELECT work.custom_fn(id) FROM jobs', 'SELECT NEXT VALUE FOR seq FROM jobs',
            'SELECT id FROM information_schema.tables', 'SELECT * FROM another.jobs',
            'SELECT x FROM (DELETE FROM jobs) a', 'WITH u AS (UPDATE jobs SET cost=1) SELECT * FROM u',
            'WITH u AS (SELECT omitted FROM jobs) SELECT COUNT(*) FROM u',
            'WITH u AS (SELECT id FROM jobs) SELECT u.state FROM u',
            'WITH u AS (SELECT id FROM u) SELECT * FROM u',
            'WITH RECURSIVE u AS (SELECT id FROM jobs) SELECT * FROM u',
            'SELECT id FROM (SELECT id FROM jobs UNION SELECT id FROM private.jobs) u',
            $base.' UNION ALL SELECT id, state FROM jobs', $base.' UNION DELETE FROM jobs',
            $base.' WHERE EXISTS (SELECT 1 FROM events e WHERE e.omitted=1)',
            $base.' WHERE id IN (SELECT id FROM jobs FOR UPDATE)',
            'SELECT j.id FROM jobs j WHERE EXISTS (SELECT 1 FROM events j WHERE j.id=1)',
            'SELECT id FROM jobs j JOIN people p ON j.person_id=p.id',
            'SELECT j.id FROM jobs j JOIN people j ON j.id=j.id',
            'SELECT j.* FROM jobs j JOIN people p ON j.omitted=p.id',
            'SELECT * FROM jobs j JOIN people p ON p.id=j.person_id',
            'SELECT id AS n, state AS N FROM jobs', 'SELECT omitted FROM jobs',
            'SELECT COUNT(omitted) FROM jobs', 'SELECT COUNT(j.*) FROM jobs j',
            'SELECT SUM(cost) OVER (PARTITION BY omitted) FROM jobs',
            'SELECT id FROM jobs GROUP BY omitted', $base.' HAVING omitted > 1',
            $base.' ORDER BY omitted', $base.' ORDER BY (SELECT SLEEP(1))',
            $base.' LIMIT -1', $base.' LIMIT 1 OFFSET -1', $base.' LIMIT 1,2,3',
            $base." WHERE state = 'unterminated", $base.' WHERE id=?', $base."\0",
            $base." WHERE state = '\xff'", $base.str_repeat(' ', 65536),
            'SELECT '.str_repeat('(', 60).'id'.str_repeat(')', 60).' FROM jobs',
        ];
        foreach ($bad as $index => $query) {
            try {
                AnalyticGuard::compile($query, $this->tables());
                $this->fail("Accepted denied statement $index");
            } catch (RuntimeException $e) {
                $this->assertSame('SQL_DENIED', $e->getMessage());
                $this->assertNull($e->getPrevious());
            }
        }
    }

    public function test_unqualified_tables_must_resolve_unambiguously_and_catalog_cannot_grant_secrets(): void
    {
        foreach ([
            $this->table('other.jobs', ['id']),
            $this->table('unsafe', ['id', 'password']),
            $this->table('mysql.user', ['name']),
            $this->table('work.jobs', ['id']),
            $this->table('work.other', ['id', 'ID']),
        ] as $badTable) {
            try {
                AnalyticGuard::compile('SELECT id FROM jobs', [...$this->tables(), $badTable]);
                $this->fail('Accepted invalid catalog or ambiguous source');
            } catch (RuntimeException $e) {
                $this->assertSame('SQL_DENIED', $e->getMessage());
            }
        }
    }
}
