<?php

namespace App\Registry;

use App\Context\PrivateImport;
use App\Support\OAuthMode;
use RuntimeException;

final class Installation
{
    private const ANALYTICS = 'analytics-mariadb-v2';

    public static function analytics(): bool
    {
        return config('installation.profile') === self::ANALYTICS && self::enabled();
    }

    public static function enabled(): bool
    {
        return in_array(config('installation.profile'), ['synthetic-mariadb-v1', self::ANALYTICS], true)
            && (config('installation.grant_mode') === 'columns'
                || (config('installation.profile') === self::ANALYTICS && config('installation.grant_mode') === 'schema'))
            && app()->environment('staging') && config('app.debug') === false
            && config('app.url') === OAuthMode::issuer() && OAuthMode::enabled()
            && config('obi.retail_pilot') === null && config('obi.retail_socket') === null
            && config('obi.demo_enabled') === false && config('obi.staging.enabled') === false
            && config('obi.staging.token_hashes') === [] && config('registry.endpoints') === []
            && config('readers.profiles') === [];
    }

    public static function endpoint(string $ref): array
    {
        if (! self::enabled()) {
            return config('registry.endpoints')[$ref] ?? [];
        }
        if ($ref !== 'installation') {
            throw new RuntimeException;
        }
        $mode = config('installation.mode');
        if ($mode === 'socket') {
            return ['mode' => $mode, 'path' => config('installation.socket')];
        }
        $port = filter_var(config('installation.port'), FILTER_VALIDATE_INT);
        if (! in_array($mode, ['loopback', 'tls_verify_identity'], true) || ! $port) {
            throw new RuntimeException;
        }

        return ['mode' => $mode, 'host' => config('installation.host'), 'port' => $port];
    }

    /** @return array<string, list<string>> */
    public static function columns(): array
    {
        $columns = config('installation.columns');
        $file = config('installation.columns_file');
        if ($file !== null) {
            if (! self::analytics() || $columns !== [] || ! is_string($file) || $file === 'reader.json') {
                throw new RuntimeException;
            }
            $raw = PrivateImport::read($file);
            $columns = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            // Only identifier keys and lists of identifiers are valid. Duplicate keys
            // would otherwise silently replace an earlier authorization.
            if (! is_array($columns) || substr_count($raw, ':') !== count($columns)) {
                throw new RuntimeException;
            }
        }
        if (! is_array($columns) || ! $columns || array_is_list($columns)) {
            throw new RuntimeException;
        }

        return $columns;
    }

    public static function profile(string $id): ?array
    {
        if (! self::enabled()) {
            return config('readers.profiles')[$id] ?? null;
        }
        $host = config('installation.account_host');
        if (! is_string($host) || ! ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)
            || (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && preg_match('/\\.[a-z]{2,}\\z/i', $host)))) {
            throw new RuntimeException;
        }

        return [
            'schema' => config('installation.schema'), 'user' => config('installation.user'),
            'columns' => self::columns(), 'credential_ref' => 'reader',
            'digest' => hash('sha256', PrivateImport::read('reader.json')),
            'account_host' => $host,
            'ca' => config('installation.mode') === 'tls_verify_identity' ? hash('sha256', self::ca()) : null,
        ] + (self::analytics() ? ['profile' => self::ANALYTICS, 'json_columns' => config('installation.json_columns')] : [])
            // Preserve existing column-mode bindings. A wider physical grant requires a new approval.
            + (config('installation.grant_mode') === 'schema' ? ['grant_mode' => 'schema'] : []);
    }

    public static function ca(): string
    {
        $path = PrivateImport::directory().'/ca.pem';
        $stat = @lstat($path);
        if (! $stat || ($stat['mode'] & 0170777) !== 0100600 || $stat['nlink'] !== 1
            || $stat['size'] > 262144 || realpath($path) !== $path) {
            throw new RuntimeException;
        }
        $pem = file_get_contents($path);
        if (! $pem || ! openssl_x509_read($pem) || str_contains($pem, 'PRIVATE KEY')) {
            throw new RuntimeException;
        }

        return $pem;
    }
}
