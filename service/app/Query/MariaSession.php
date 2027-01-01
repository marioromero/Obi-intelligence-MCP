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
        [$version,$db,$user,$role,$mode,$timeout,$charset,$lower,$timezone] = $pdo->query('SELECT VERSION(), DATABASE(), CURRENT_USER(), CURRENT_ROLE(), @@sql_mode, @@max_statement_time, @@character_set_connection, @@lower_case_table_names, @@session.time_zone')->fetchAll(PDO::FETCH_NUM)[0];
        $modes = explode(',', $mode);
        $expected = explode(',', self::MODE);
        sort($modes);
        sort($expected);
        if (! str_contains($version, '-MariaDB') || $db !== $profile->schema || $user !== $profile->user.'@'.$profile->accountHost
            || $role !== null || $modes !== $expected || (float) $timeout !== (float) $profile->limits['seconds']
            || $charset !== 'utf8mb4' || (int) $lower !== 0 || $timezone !== '+00:00') {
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
                    if (! preg_match('/\AGRANT USAGE ON \*\.\* TO (?:\x60PUBLIC\x60|PUBLIC)\z/i', $grant)) {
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
        $grants = $pdo->query('SHOW GRANTS');
        try {
            $grants->setFetchMode(PDO::FETCH_COLUMN, 0);
            ColumnGrants::verify($profile, $grants);
        } finally {
            $grants->closeCursor();
        }
        if ($profile->grantMode === 'schema') {
            // Database privileges can also match a less specific host entry for
            // the same username. Check effective visibility independently.
            $visible = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
            $allowed = ['information_schema', ...$profile->schemas()];
            sort($visible, SORT_STRING);
            sort($allowed, SORT_STRING);
            if ($visible !== $allowed) {
                throw new RuntimeException;
            }
        }
    }
}
