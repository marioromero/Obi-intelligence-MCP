<?php

// Standalone preflight from a pinned Git blob. No Laravel bootstrap or account files.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
$report = [
    'probe' => 'OBI-070-cpanel-v1',
    'php_cli' => PHP_VERSION,
    'php64' => PHP_INT_SIZE === 8,
    'missing' => array_values(array_filter(['pdo_sqlite', 'sqlite3', 'openssl', 'sodium', 'mbstring', 'ctype', 'fileinfo', 'xml', 'curl'], fn ($name) => ! extension_loaded($name))),
    'sqlite_read_only' => false,
    'private_lock' => false,
    'cpanel_mysql_version' => null,
    'web_isolation' => 'UNVERIFIED',
    'deployment' => 'NOT_RUN',
];
try {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $db->exec('CREATE TABLE sample(n INTEGER)');
    $db->exec('INSERT INTO sample VALUES(1),(2)');
    $db->exec('PRAGMA query_only=ON');
    $readOnly = $db->querySingle('PRAGMA query_only') === 1;
    $guard = $db->setAuthorizer(static fn (int $op) => in_array($op, [SQLite3::SELECT, SQLite3::FUNCTION, SQLite3::READ], true) ? SQLite3::OK : SQLite3::DENY);
    $q = $db->prepare('SELECT SUM(n) FROM sample');
    $ok = $q->readOnly() && $q->execute()->fetchArray(SQLITE3_NUM) === [3];
    try {
        $db->exec("ATTACH ':memory:' AS other");
    } catch (Throwable) {
        $report['sqlite_read_only'] = $readOnly && $guard && $ok;
    }
    $db->close();
} catch (Throwable) {
    $report['sqlite_read_only'] = false;
}
$path = null;
try {
    $home = realpath((string) getenv('HOME'));
    if (! $home || $home === '/' || ! getenv('HOME') || preg_match('~/(public_html|www|htdocs|public)(/|$)~i', $home)) {
        throw new RuntimeException;
    }
    $tmp = $home.'/.obi-check-'.bin2hex(random_bytes(12));
    if (! mkdir($tmp, 0700)) {
        throw new RuntimeException;
    }
    $path = $tmp;
    $lock = fopen($path, 'r');
    $report['private_lock'] = $lock && (fileperms($path) & 0777) === 0700 && flock($lock, LOCK_EX | LOCK_NB);
    if ($lock) {
        fclose($lock);
    }
} catch (Throwable) {
    $report['private_lock'] = false;
} finally {
    if ($path !== null && ! rmdir($path)) {
        $report['private_lock'] = false;
    }
}
// Optional cPanel metadata, not proof of the effective SQL session or grants.
try {
    if (is_executable('/usr/local/cpanel/bin/uapi') && function_exists('proc_open')) {
        $proc = proc_open(['/usr/local/cpanel/bin/uapi', '--output=json', 'Variables', 'get_server_information', 'name-1=mysql_version'],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($proc)) {
            $raw = stream_get_contents($pipes[1], 65536);
            fclose($pipes[1]);
            $rc = proc_close($proc);
            $r = json_decode($raw, true)['result'] ?? [];
            $v = $r['data']['mysql_version'] ?? null;
            if ($rc === 0 && ($r['status'] ?? 0) == 1 && is_string($v) && preg_match('/\A(\d+\.\d+(?:\.\d+)?)(?:-MariaDB.*)?\z/iD', $v, $m)) {
                $report['cpanel_mysql_version'] = $m[1];
            }
        }
    }
} catch (Throwable) {
    $report['cpanel_mysql_version'] = null;
}
$report['cli_ready'] = PHP_VERSION_ID >= 80300 && ! $report['missing'] && $report['php64'] && $report['sqlite_read_only'] && $report['private_lock'];
echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
exit($report['cli_ready'] ? 0 : 1);
