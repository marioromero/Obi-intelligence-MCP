<?php

namespace App\Query;

use App\Context\Catalog;
use App\Context\Metadata;
use App\Context\PrivateImport;
use App\Pilot\PilotMode;
use App\Registry\Installation;
use App\Support\ControlDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final readonly class ReaderProfile
{
    private function __construct(
        private string $sourceId,
        public string $schema,
        public string $user,
        public array $columns,
        public string $socket,
        private string $reference,
        private string $digest,
        public string $binding,
        public array $limits,
        private array $endpoint,
        public string $accountHost,
        private ?string $caDigest,
        public bool $analytics,
        public array $jsonColumns,
        public string $grantMode = 'columns',
    ) {}

    public static function resolve(string $id): self
    {
        $source = Catalog::source(DB::connection(ControlDatabase::CONNECTION), $id);
        $endpoint = Installation::endpoint($source->endpoint_ref);
        $profiles = config('readers.profiles');
        $single = Installation::enabled();
        $analytics = Installation::analytics();
        $profile = Installation::profile($id) ?? [];
        $mode = config('installation.grant_mode');
        if ($mode !== 'columns' && ! ($analytics && $mode === 'schema' && ($profile['grant_mode'] ?? null) === 'schema')) {
            throw new RuntimeException;
        }
        $name = $single ? '/\A[a-zA-Z][a-zA-Z0-9_]{0,31}\z/' : '/\Aobi_[a-z0-9_]{1,28}\z/';
        $schema = $single ? '/\A[a-zA-Z][a-zA-Z0-9_]{0,63}\z/' : '/\Aobi_[a-z0-9_]{1,60}\z/';
        if ((! $single && $endpoint['mode'] !== 'socket') || count($profile) !== ($analytics ? 9 + (int) ($mode === 'schema') : ($single ? 7 : 5))
            || ($single && ($source->code !== 'company' || $source->driver !== 'mariadb' || $source->endpoint_ref !== 'installation')) || ($profile['credential_ref'] ?? null) !== $source->credential_ref
            || ! preg_match('/\A[a-f0-9]{64}\z/', $profile['digest'] ?? '')
            || ! preg_match($name, $profile['user'] ?? '')
            || ! preg_match($schema, $profile['schema'] ?? '')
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
        if ($analytics && count($profile['columns']) !== count($source->policy['allowlist'])) {
            throw new RuntimeException;
        }
        foreach ($profile['columns'] as $table => $columns) {
            if (! in_array($table, $source->policy['allowlist'], true) || ! is_array($columns) || ! array_is_list($columns)
                || ! $columns || count($columns) > ($analytics ? 4096 : 64)) {
                throw new RuntimeException;
            }
            $seen = [];
            foreach ($columns as $column) {
                if (! is_string($column) || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $column)
                    || ($analytics && ! Metadata::safeName($column)) || isset($seen[strtolower($column)])) {
                    throw new RuntimeException;
                }
                $seen[strtolower($column)] = true;
            }
        }

        $json = [];
        if ($analytics) {
            if (! is_array($profile['json_columns']) || ! array_is_list($profile['json_columns'])) {
                throw new RuntimeException;
            }
            foreach ($profile['json_columns'] as $reference) {
                if (! is_string($reference) || ! ($dot = strrpos($reference, '.')) || isset($json[$reference])
                    || ! in_array(substr($reference, $dot + 1), $profile['columns'][substr($reference, 0, $dot)] ?? [], true)) {
                    throw new RuntimeException;
                }
                $json[$reference] = true;
            }
        }

        $reader = new self(
            $id, $profile['schema'], $profile['user'], $profile['columns'], $endpoint['path'] ?? '',
            $source->credential_ref, $profile['digest'], Catalog::binding($source), $source->policy,
            $endpoint, $profile['account_host'] ?? 'localhost', $profile['ca'] ?? null, $analytics, $json, $mode,
        );
        if ($mode === 'schema' && ! in_array($reader->schema, $reader->schemas(), true)) {
            throw new RuntimeException;
        }

        return $reader;
    }

    /** @return list<string> Physical databases selected by the private projection. */
    public function schemas(): array
    {
        $schemas = [];
        foreach (array_keys($this->columns) as $key) {
            $schemas[$this->relation($key)[0]] = true;
        }

        return array_keys($schemas);
    }

    /** @return array{string, string} Physical schema and relation for an authorized profile key. */
    public function relation(string $name): array
    {
        if (! isset($this->columns[$name])) {
            throw new RuntimeException;
        }

        return str_contains($name, '.') ? explode('.', $name, 2) : [$this->schema, $name];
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

    public function tls(): bool
    {
        return $this->endpoint['mode'] === 'tls_verify_identity';
    }

    public function connect(): PDO
    {
        $single = Installation::enabled();
        if ($this->grantMode !== config('installation.grant_mode') || ($this->analytics && ! Installation::analytics())) {
            throw new RuntimeException;
        }
        if ($single) {
            if ($this->analytics !== Installation::analytics() || $this->endpoint !== Installation::endpoint('installation')) {
                throw new RuntimeException;
            }
        } elseif (app()->environment('staging')) {
            PilotMode::assertReader($this->sourceId, $this->schema, $this->user, $this->reference, $this->columns, $this->limits, $this->socket);
        } elseif (! app()->runningUnitTests() || getenv('OBI_TEST_SOCKET') !== $this->socket) {
            throw new RuntimeException;
        }
        $options = [];
        if ($this->endpoint['mode'] === 'socket') {
            if (realpath($this->socket) !== $this->socket || filetype($this->socket) !== 'socket'
                || (! $single && (fileperms(dirname($this->socket)) & 0077) !== 0)) {
                throw new RuntimeException;
            }
            $dsn = "unix_socket={$this->socket}";
        } else {
            if (! $single || ! in_array($this->endpoint['mode'], ['loopback', 'tls_verify_identity'], true)) {
                throw new RuntimeException;
            }
            $dsn = "host={$this->endpoint['host']};port={$this->endpoint['port']}";
            if ($this->tls()) {
                if (! extension_loaded('mysqlnd') || $this->caDigest !== hash('sha256', Installation::ca())) {
                    throw new RuntimeException;
                }
                $options = [PDO::MYSQL_ATTR_SSL_CA => PrivateImport::directory().'/ca.pem', PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            }
        }
        $old = ini_set('mysqlnd.net_read_timeout', '6');
        if ($old === false) {
            throw new RuntimeException;
        }
        try {
            return new PDO("mysql:{$dsn};dbname={$this->schema};charset=utf8mb4", $this->user, $this->password(), $options + [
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
