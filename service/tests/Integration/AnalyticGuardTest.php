<?php

namespace Tests\Integration;

use App\Query\AnalyticGuard;
use App\Query\QueryPage;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AnalyticGuardTest extends TestCase
{
    public function test_native_prepares_with_a_dedicated_reader_across_a_table_and_a_view(): void
    {
        $socket = getenv('OBI_TEST_SOCKET');
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertMatchesRegularExpression('~^/tmp/obi-ci-[a-zA-Z0-9]{8}/db\.sock$~D', (string) $socket);
        $this->assertSame($socket, realpath($socket));

        $dsn = "mysql:unix_socket=$socket;charset=utf8mb4";
        $root = new PDO($dsn, 'root', '');
        $suffix = bin2hex(random_bytes(5));
        $work = 'guard_work_'.$suffix;
        $directory = 'guard_dir_'.$suffix;
        $reader = 'guard_read_'.$suffix;
        $account = "'$reader'@'localhost'";
        $pass = bin2hex(random_bytes(32));
        try {
            $root->exec("CREATE DATABASE $work CHARACTER SET utf8mb4");
            $root->exec("CREATE DATABASE $directory CHARACTER SET utf8mb4");
            $root->exec("CREATE TABLE $work.jobs (id INT PRIMARY KEY,person_id INT,opened DATETIME,cost INT,note JSON,hidden INT) ENGINE=InnoDB");
            $root->exec("CREATE TABLE $directory.people (id INT PRIMARY KEY,name VARCHAR(100),hidden INT) ENGINE=InnoDB");
            $root->exec("CREATE SQL SECURITY DEFINER VIEW $directory.detail AS SELECT id,name,hidden FROM $directory.people");
            $root->exec("INSERT INTO $directory.people VALUES (10,'Ana O''Neil',0),(20,'Test',0)");
            $root->exec("INSERT INTO $work.jobs VALUES
                (1,10,'2025-01-31 23:00:00',20,JSON_OBJECT('stage','draft'),0),
                (2,10,'2025-02-01 00:00:00',50,JSON_OBJECT('stage','ready'),0),
                (3,20,'2025-02-03 10:00:00',100,JSON_OBJECT('stage','other'),0)");
            $root->exec("CREATE USER $account IDENTIFIED BY '$pass'");
            $root->exec("GRANT SELECT (id,person_id,opened,cost,note) ON $work.jobs TO $account");
            $root->exec("GRANT SELECT (id,name) ON $directory.detail TO $account");
            $db = new PDO($dsn.";dbname=$work", $reader, $pass, [
                PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => true,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            ]);
            $db->exec("SET SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_BACKSLASH_ESCAPES',time_zone='+00:00',max_statement_time=5");
            $db->exec('START TRANSACTION READ ONLY');
            $column = fn ($name) => (object) ['name' => $name];
            $tables = [
                (object) ['name' => "$work.jobs", 'columns' => array_map($column, ['id', 'person_id', 'opened', 'cost', 'note'])],
                (object) ['name' => "$directory.detail", 'columns' => array_map($column, ['id', 'name'])],
            ];

            $statement = <<<SQL
                WITH ranked AS (
                    SELECT j.*, p.name,
                           ROW_NUMBER() OVER (PARTITION BY j.person_id ORDER BY j.opened DESC,j.id DESC) AS rn
                    FROM $work.jobs j JOIN $directory.detail p ON p.id=j.person_id
                    WHERE LOWER(p.name) NOT LIKE '%test%'
                )
                SELECT name, JSON_UNQUOTE(JSON_EXTRACT(note,'$.stage')) AS stage,
                       DATE_FORMAT(opened,'%Y-%m') AS cohort, cost
                FROM ranked WHERE rn=1 AND name='Ana O''Neil'
                UNION ALL SELECT name, 'first', '2025-01', cost FROM ranked WHERE rn=2
                ORDER BY cost DESC, name LIMIT 2
                SQL;
            $plan = AnalyticGuard::compile($statement, $tables);
            [$sql, $args] = $plan;
            $this->assertStringNotContainsString('hidden', $sql);
            foreach ([['Ana O\'Neil', 'ready', '2025-02', '50'], ['Ana O\'Neil', 'first', '2025-01', '20']] as $offset => $expected) {
                [$page] = QueryPage::limit($plan, $offset, 1);
                $stmt = $db->prepare($sql.$page);
                $stmt->execute($args);
                $this->assertSame($expected, $stmt->fetch(PDO::FETCH_NUM));
                $stmt->closeCursor();
            }

            [$sql,$args] = AnalyticGuard::compile(<<<SQL
                SELECT j.person_id, SUM(CASE WHEN cost>0 THEN cost ELSE 0 END) AS attributed,
                       COUNT(DISTINCT j.id) AS n, TIMESTAMPDIFF(HOUR, MIN(j.opened), MAX(j.opened)) AS elapsed
                FROM $work.jobs j WHERE NOT EXISTS (
                    SELECT 1 FROM $directory.detail p WHERE p.id=j.person_id AND LOWER(p.name) LIKE '%test%'
                )
                GROUP BY j.person_id HAVING n>=2 ORDER BY attributed DESC
                SQL, $tables);
            $stmt = $db->prepare($sql);
            $stmt->execute($args);
            $this->assertSame([['10', '70', '2', '1']], $stmt->fetchAll(PDO::FETCH_NUM));
            $stmt->closeCursor();

            foreach (["SELECT hidden FROM $directory.detail", "UPDATE $work.jobs SET cost=0 WHERE id=0"] as $denied) {
                try {
                    AnalyticGuard::compile($denied, $tables);
                    $this->fail('Compiler must reject an unauthorized request');
                } catch (RuntimeException $e) {
                    $this->assertSame('SQL_DENIED', $e->getMessage());
                }
                try {
                    $db->query($denied);
                    $this->fail('MariaDB must independently reject the request');
                } catch (PDOException $e) {
                    $this->assertContains($e->errorInfo[1], [1142, 1143, 1792]);
                }
            }
            $db->exec('ROLLBACK');
        } finally {
            unset($stmt, $db);
            $root->exec("DROP USER IF EXISTS $account");
            $root->exec("DROP DATABASE IF EXISTS $work");
            $root->exec("DROP DATABASE IF EXISTS $directory");
        }
    }
}
