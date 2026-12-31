<?php

namespace App\Query;

use App\Context\PrivateImport;
use PDO;
use RuntimeException;

final class MariaSession
{
    private const MODE = 'ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_BACKSLASH_ESCAPES';

    public function run(ReaderProfile $profile, callable $operation): mixed
    {
        // One shared slot for all sources on a single host, released by the OS on process exit.
        $lock = fopen(PrivateImport::directory(), 'r');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException;
        }
        try {
            $pdo = $profile->connect();
            $seconds = (int) $profile->limits['seconds'];
            $pdo->exec("SET SESSION sql_mode='".self::MODE."', time_zone='+00:00', max_statement_time=$seconds, sql_quote_show_create=1");
            $this->verify($pdo, $profile);
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION READ ONLY');
            try {
                return $operation($pdo);
            } finally {
                $pdo->exec('ROLLBACK');
            }
        } finally {
            unset($pdo);
            fclose($lock);
        }
    }

    private function verify(PDO $pdo, ReaderProfile $profile): void
    {
        [$version,$db,$user,$role,$mode,$timeout,$charset,$lower] = $pdo->query('SELECT VERSION(), DATABASE(), CURRENT_USER(), CURRENT_ROLE(), @@sql_mode, @@max_statement_time, @@character_set_connection, @@lower_case_table_names')->fetchAll(PDO::FETCH_NUM)[0];
        $modes = explode(',', $mode);
        $expected = explode(',', self::MODE);
        sort($modes);
        sort($expected);
        if (! preg_match('/^11\.8\.\d+-MariaDB/', $version) || $db !== $profile->schema || $user !== $profile->user.'@localhost'
            || $role !== null || $modes !== $expected || (float) $timeout !== (float) $profile->limits['seconds']
            || $charset !== 'utf8mb4' || (int) $lower !== 0) {
            throw new RuntimeException;
        }
        $usage = false;
        $remaining = $profile->columns;
        $account = preg_quote($profile->user, '/');
        $schema = preg_quote($profile->schema, '/');

        $grants = $pdo->query('SHOW GRANTS');
        while (($line = $grants->fetchColumn()) !== false) {
            $line = preg_replace('/\x60([A-Za-z0-9_]+)\x60/', '$1', $line);
            if (preg_match("/\AGRANT USAGE ON \*\.\* TO $account@localhost(?: IDENTIFIED BY PASSWORD '[*A-F0-9]{41}')?\z/", $line)) {
                $usage = true;

                continue;
            }
            if (! preg_match("/\AGRANT SELECT\s*\(([a-zA-Z0-9_, ]+)\) ON $schema\.([a-zA-Z0-9_]+) TO $account@localhost\z/", $line, $m)
                || ! isset($remaining[$m[2]])) {
                throw new RuntimeException;
            }
            $actual = array_map('trim', explode(',', $m[1]));
            sort($actual);
            sort($remaining[$m[2]]);
            if ($actual !== $remaining[$m[2]]) {
                throw new RuntimeException;
            }
            unset($remaining[$m[2]]);
        }
        $grants->closeCursor();
        if (! $usage || $remaining) {
            throw new RuntimeException;
        }
    }
}
