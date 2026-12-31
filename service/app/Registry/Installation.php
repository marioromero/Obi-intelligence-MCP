<?php

namespace App\Registry;

use App\Context\PrivateImport;
use App\Support\OAuthMode;
use RuntimeException;

final class Installation
{
    public static function enabled(): bool
    {
        return config('installation.profile') === 'synthetic-mariadb-v1'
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
            'columns' => config('installation.columns'), 'credential_ref' => 'reader',
            'digest' => hash('sha256', PrivateImport::read('reader.json')),
            'account_host' => $host,
            'ca' => config('installation.mode') === 'tls_verify_identity' ? hash('sha256', self::ca()) : null,
        ];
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
