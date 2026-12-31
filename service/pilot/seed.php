<?php

use Offline\Provision;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/Provision.php';

try {
    $socket = getenv('OBI_RETAIL_SOCKET');
    $dir = getenv('OBI_CONTEXT_DIRECTORY');
    if (! $socket || ! $dir || ! preg_match('~\A(/[a-zA-Z0-9_-]+)+/db\.sock\z~', $socket)
        || realpath($socket) !== $socket || filetype($socket) !== 'socket' || (fileperms(dirname($socket)) & 0077) !== 0
        || count(scandir($dir)) !== 2 || str_starts_with($dir.'/', dirname(__DIR__, 2).'/')) {
        throw new RuntimeException;
    }
    $db = new PDO("mysql:unix_socket=$socket", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if (array_diff($db->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), ['mysql', 'sys', 'information_schema', 'performance_schema'])) {
        throw new RuntimeException;
    }
    Provision::seed($db, $dir);
    echo "Retail fixture ready\n";
} catch (Throwable) {
    fwrite(STDERR, "Fixture refused. Discard the isolated instance.\n");
    exit(1);
}
