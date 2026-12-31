<?php

namespace App\Query;

use App\Context\PrivateImport;
use App\Registry\Installation;
use PDO;
use PDOException;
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
        if (! str_contains($version, '-MariaDB') || $db !== $profile->schema || $user !== $profile->user.'@'.$profile->accountHost
            || $role !== null || $modes !== $expected || (float) $timeout !== (float) $profile->limits['seconds']
            || $charset !== 'utf8mb4' || (int) $lower !== 0) {
            throw new RuntimeException;
        }
        if ($profile->tls()) {
            $tls = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_version'")->fetchAll(PDO::FETCH_NUM);
            if (! in_array($tls[0][1] ?? null, ['TLSv1.2', 'TLSv1.3'], true)) {
                throw new RuntimeException;
            }
        }
        if (Installation::enabled()) {
            try {
                $public = $pdo->query('SHOW GRANTS FOR PUBLIC')->fetchAll(PDO::FETCH_COLUMN);
                foreach ($public as $grant) {
                    if (! preg_match('/\AGRANT USAGE ON \*\.\* TO \x60?PUBLIC\x60?\z/i', $grant)) {
                        throw new RuntimeException;
                    }
                }
            } catch (PDOException $e) {
                // ER_NONEXISTING_GRANT means PUBLIC has never been granted anything.
                if (($e->errorInfo[1] ?? 0) !== 1141) {
                    throw new RuntimeException;
                }
            }
        }
        $usage = false;
        $remaining = $profile->columns;
        $account = preg_quote($profile->user, '/').'@'.preg_quote($profile->accountHost, '/');
        $require = $profile->tls() ? ' REQUIRE SSL' : '';
        $schema = preg_quote($profile->schema, '/');

        $grants = $pdo->query('SHOW GRANTS');
        while (($line = $grants->fetchColumn()) !== false) {
            $line = preg_replace('/\x60([A-Za-z0-9_.:-]+)\x60/', '$1', $line);
            if (preg_match("/\AGRANT USAGE ON \*\.\* TO {$account}(?: IDENTIFIED BY PASSWORD '[*A-F0-9]{41}')?{$require}\z/", $line)) {
                $usage = true;

                continue;
            }
            if (! preg_match("/\AGRANT SELECT\s*\(([a-zA-Z0-9_, ]+)\) ON $schema\.([a-zA-Z0-9_]+) TO {$account}\z/", $line, $m)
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
