<?php

namespace Tests\Feature;

use App\Query\SelectGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SelectGuardTest extends TestCase
{
    public function test_only_rebuilt_approved_expressions_are_executable(): void
    {
        $tables = json_decode(file_get_contents(__DIR__.'/../Fixtures/workshop.json'))->tables;
        [$sql,$values] = SelectGuard::compile("SELECT j.state AS status_label, SUM(p.cost) AS gross FROM jobs AS j JOIN parts AS p ON j.id = p.job_id WHERE j.state = 'closed' AND j.id > 0 GROUP BY j.state HAVING SUM(p.cost) > 1 ORDER BY j.state DESC", $tables);
        $this->assertSame(['closed'], $values);
        $this->assertStringNotContainsString('closed', $sql);
        $this->assertStringContainsString('WHERE '.chr(96).'j'.chr(96).'.'.chr(96).'state'.chr(96).' = ?', $sql);
        foreach (['COUNT(*) AS n', 'YEAR(j.closed_on) AS yr', 'j.id * 2 AS doubled', 'ABS(j.id) AS positive'] as $expr) {
            $this->assertNotEmpty(SelectGuard::compile("SELECT $expr FROM jobs AS j", $tables)[0]);
        }
    }

    public function test_non_supported_or_ambiguous_constructs_are_rejected(): void
    {
        $tables = json_decode(file_get_contents(__DIR__.'/../Fixtures/workshop.json'))->tables;
        $q = 'SELECT j.id FROM jobs AS j';
        foreach (['', 'DELETE FROM jobs', 'SET @x=1', 'SELECT * FROM jobs', 'SELECT id FROM jobs', 'SELECT j.* FROM jobs AS j',
            'SELECT j.hidden FROM jobs AS j', 'SELECT j.id FROM mysql.jobs AS j', 'SELECT j.id FROM hidden AS j',
            'SELECT t.id FROM information_schema.tables AS t', 'SELECT 1', 'SELECT @x FROM jobs',
            'SELECT j.id, j.id FROM jobs AS j', 'SELECT j.id AS n, j.state AS N FROM jobs AS j',
            'SELECT SLEEP(1) AS n FROM jobs', 'SELECT LOAD_FILE(j.state) AS n FROM jobs AS j',
            'SELECT COUNT(j.hidden) AS n FROM jobs AS j', 'SELECT unknown(j.id) AS n FROM jobs AS j',
            'SELECT (SELECT j.id FROM jobs AS j) AS n FROM jobs', 'WITH RECURSIVE t AS (SELECT 1) SELECT * FROM t',
            'SELECT /*! STRAIGHT_JOIN */ j.id FROM jobs AS j', 'SELECT SQL_CALC_FOUND_ROWS j.id FROM jobs AS j',
            $q.' WHERE j.hidden = 0', $q.' GROUP BY j.hidden', $q.' ORDER BY j.hidden DESC', $q.' HAVING SUM(j.hidden) > 1',
            $q.' JOIN parts AS p ON j.id = p.hidden', $q.' JOIN parts AS j ON j.id = j.id',
            $q.' FOR UPDATE', $q.' LOCK IN SHARE MODE', $q.'; DELETE FROM jobs', $q.' UNION '.$q,
            $q.' INTO OUTFILE 1', $q.' /*+ hint */', $q.' -- comment', $q.' WHERE j.id IN (SELECT parts.id FROM parts)',
            $q." WHERE j.state = 'a' OR 1=1", $q.str_repeat(' ', 65536)] as $bad) {
            try {
                SelectGuard::compile($bad, $tables);
                $this->fail('Unsafe statement accepted');
            } catch (RuntimeException $e) {
                $this->assertSame('SQL_DENIED', $e->getMessage());
                $this->assertNull($e->getPrevious());
            }
        }
    }
}
