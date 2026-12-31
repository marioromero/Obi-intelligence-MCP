<?php

namespace App\Query;

use App\Context\Catalog;
use App\Context\PrivateImport;
use App\Pilot\PilotMode;
use App\Support\ControlDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final readonly class ReaderProfile
{
    private function __construct(private string $sourceId, public string $schema, public string $user, public array $columns, public string $socket, private string $reference, private string $digest, public string $binding, public array $limits) {}

    public static function resolve(string $id): self
    {
        $source = Catalog::source(DB::connection(ControlDatabase::CONNECTION), $id);
        $endpoint = config('registry.endpoints')[$source->endpoint_ref];
        $profiles = config('readers.profiles');
        $profile = $profiles[$id] ?? [];
        if ($endpoint['mode'] !== 'socket' || count($profile) !== 5 || ($profile['credential_ref'] ?? null) !== $source->credential_ref
            || ! preg_match('/\A[a-f0-9]{64}\z/', $profile['digest'] ?? '')
            || ! preg_match('/\Aobi_[a-z0-9_]{1,28}\z/', $profile['user'] ?? '')
            || ! preg_match('/\Aobi_[a-z0-9_]{1,60}\z/', $profile['schema'] ?? '')
            || ! is_array($profile['columns'] ?? null) || ! $profile['columns'] || ! config('context.web_roots')) {
            throw new RuntimeException;
        }
        foreach ($profiles as $key => $other) {
            if ($key === $id) {
                continue;
            }
            foreach (['schema', 'user', 'credential_ref', 'digest'] as $field) {
                if ($profile[$field] === ($other[$field] ?? null)) {
                    throw new RuntimeException;
                }
            }
        }
        foreach ($profile['columns'] as $table => $columns) {
            if (! in_array($table, $source->policy['allowlist'], true) || ! is_array($columns) || ! array_is_list($columns)
                || ! $columns || count($columns) > 64 || count(array_unique(array_map('strtolower', $columns))) !== count($columns)) {
                throw new RuntimeException;
            }
            foreach ($columns as $column) {
                if (! is_string($column) || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $column)) {
                    throw new RuntimeException;
                }
            }
        }

        return new self($id, $profile['schema'], $profile['user'], $profile['columns'], $endpoint['path'], $source->credential_ref, $profile['digest'], Catalog::binding($source), $source->policy);
    }

    public function verifyCredential(): void
    {
        $this->password();
    }

    private function password(): string
    {
        $raw = PrivateImport::read($this->reference.'.json');
        $path = PrivateImport::directory().'/'.$this->reference.'.json';
        if ((fileperms(dirname($path)) & 0777) !== 0700 || (fileperms($path) & 0777) !== 0600) {
            throw new RuntimeException;
        }
        $pass = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        if (! is_string($pass) || ! preg_match('/\A[a-f0-9]{64}\z/', $pass) || ! hash_equals($this->digest, hash('sha256', $raw))) {
            throw new RuntimeException;
        }

        return $pass;
    }

    public function connect(): PDO
    {
        if (app()->environment('staging')) {
            PilotMode::assertReader($this->sourceId, $this->schema, $this->user, $this->reference, $this->columns, $this->limits, $this->socket);
        } elseif (! app()->runningUnitTests() || getenv('OBI_TEST_SOCKET') !== $this->socket) {
            throw new RuntimeException;
        }
        if (realpath($this->socket) !== $this->socket || filetype($this->socket) !== 'socket'
            || (fileperms(dirname($this->socket)) & 0077) !== 0) {
            throw new RuntimeException;
        }
        $old = ini_set('mysqlnd.net_read_timeout', '6');
        if ($old === false) {
            throw new RuntimeException;
        }
        try {
            return new PDO("mysql:unix_socket={$this->socket};dbname={$this->schema};charset=utf8mb4", $this->user, $this->password(), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false, PDO::ATTR_TIMEOUT => 3, PDO::ATTR_STRINGIFY_FETCHES => true,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false, PDO::MYSQL_ATTR_LOCAL_INFILE => false,
                PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
            ]);
        } finally {
            ini_set('mysqlnd.net_read_timeout', $old);
        }
    }
}
