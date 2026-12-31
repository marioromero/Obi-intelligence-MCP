<?php

namespace App\Registry;

use App\Pilot\PilotMode;
use App\Pilot\Retail;
use InvalidArgumentException;

final class SourceConfig
{
    public static function check(array $source): void
    {
        foreach (['code', 'endpoint_ref', 'credential_ref'] as $field) {
            self::requireValid(is_string($source[$field] ?? null) && preg_match('/\A[a-z][a-z0-9_-]{0,62}\z/', $source[$field]));
        }
        if (($source['driver'] ?? null) === 'retail_memory') {
            $shop = $source['code'];
            self::requireValid(PilotMode::memory()
                && (Retail::SHOPS[$shop] ?? null) === $source['id']
                && $source['dialect'] === 'sqlite' && $source['endpoint_ref'] === 'memory'
                && $source['credential_ref'] === 'none' && $source['policy'] === Retail::POLICY);

            return;
        }
        self::requireValid($source['driver'] === 'mariadb' && $source['dialect'] === 'mariadb');
        $endpoints = config('registry.endpoints');
        self::requireValid(is_array($endpoints));
        self::endpoint($endpoints[$source['endpoint_ref']] ?? []);

        $policy = $source['policy'];
        self::requireValid(is_array($policy) && count($policy) === 5 && ($policy['version'] ?? null) === 1);
        foreach (['rows' => 1000, 'seconds' => 5, 'bytes' => 1048576] as $key => $max) {
            self::requireValid(is_int($policy[$key] ?? null) && $policy[$key] > 0 && $policy[$key] <= $max);
        }
        $views = $policy['allowlist'] ?? null;
        self::requireValid(is_array($views) && array_is_list($views) && count($views) >= 1 && count($views) <= 100);
        foreach ($views as $view) {
            self::requireValid(is_string($view) && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,63}\z/', $view));
        }
    }

    private static function endpoint(array $endpoint): void
    {
        $mode = $endpoint['mode'] ?? null;
        if ($mode === 'socket') {
            self::requireValid(count($endpoint) === 2 && is_string($endpoint['path'] ?? null)
                && preg_match('~\A(?:/[a-zA-Z0-9_-]+)+\.sock\z~', $endpoint['path']));

            return;
        }
        $host = $endpoint['host'] ?? null;
        $port = $endpoint['port'] ?? null;
        self::requireValid(is_string($host) && is_int($port) && $port >= 1 && $port <= 65535);
        $private = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && preg_match('/\A(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $host);
        // TLS supports canonical DNS names only. No DNS lookups or sockets here.
        self::requireValid(count($endpoint) === 3 && match ($mode) {
            'loopback' => in_array($host, ['127.0.0.1', '::1'], true),
            'private_authorized' => $private,
            'tls_verify_identity' => filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && preg_match('/\.[a-zA-Z]{2,}\z/', $host)
                && ! preg_match('/(?:^|\.)(localhost|local|internal|metadata)(?:\.|$)/i', $host),
            default => false,
        });
    }

    private static function requireValid(bool $valid): void
    {
        if (! $valid) {
            throw new InvalidArgumentException('Invalid source configuration.');
        }
    }
}
