<?php

namespace App\Support;

final class OAuthMode
{
    public const SCOPE = 'mcp:use';

    public static function enabled(): bool
    {
        if (! filter_var(config('obi.oauth.enabled', false), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        // Staging pilot only; production/local default fail closed. Testing is
        // allowed for the real OAuth feature suite with explicit opt-in.
        if (! app()->environment(['staging', 'testing'])) {
            return false;
        }

        if (! self::isHttpsUrl(self::issuer())) {
            return false;
        }

        if (config('session.secure') !== true
            || config('session.http_only') !== true
            || config('session.encrypt') !== true
            || config('session.driver') !== 'file'
            || ! in_array(strtolower((string) config('session.same_site', 'lax')), ['lax', 'strict'], true)) {
            return false;
        }

        $sessionFiles = config('session.files');

        if (! is_string($sessionFiles)
            || $sessionFiles === ''
            || ! is_dir($sessionFiles)
            || ! is_writable($sessionFiles)
            || str_starts_with(str_replace('\\', '/', $sessionFiles), rtrim(str_replace('\\', '/', public_path()), '/').'/')) {
            return false;
        }

        if (app()->environment('staging') && config('cache.default') !== 'file') {
            return false;
        }

        if (! ControlDatabase::ready() || ! self::keysReady()) {
            return false;
        }

        return true;
    }

    public static function keysPath(): string
    {
        $configured = config('obi.oauth.keys_path');

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim($configured, '/\\');
        }

        return rtrim(storage_path('oauth'), '/\\');
    }

    public static function keysReady(): bool
    {
        $path = self::keysPath();

        return is_file($path.'/oauth-private.key') && is_file($path.'/oauth-public.key');
    }

    public static function issuer(): string
    {
        $issuer = config('obi.oauth.issuer');

        if (! is_string($issuer) || trim($issuer) === '') {
            $issuer = config('app.url');
        }

        return rtrim((string) $issuer, '/');
    }

    /**
     * @return list<string>
     */
    public static function resources(): array
    {
        $issuer = self::issuer();

        return [$issuer, $issuer.'/mcp'];
    }

    public static function allowsResource(string $resource): bool
    {
        $resource = trim($resource);

        if ($resource === '') {
            return false;
        }

        $normalized = rtrim($resource, '/');

        foreach (self::resources() as $allowed) {
            if ($normalized === rtrim($allowed, '/')) {
                return true;
            }
        }

        return false;
    }

    public static function protectedResourceMetadataUrl(string $path = 'mcp'): string
    {
        return self::issuer().'/.well-known/oauth-protected-resource/'.ltrim($path, '/');
    }

    private static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && ! empty($parts['host'])
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }
}
