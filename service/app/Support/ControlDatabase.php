<?php

namespace App\Support;

final class ControlDatabase
{
    public const CONNECTION = 'obi_control';

    /**
     * The control connection must be an explicitly configured SQLite database,
     * isolated from the default (future enterprise) connection and web root.
     */
    public static function configured(): bool
    {
        return self::canonicalPath() !== null;
    }

    public static function ready(): bool
    {
        $path = self::canonicalPath();

        if ($path === null) {
            return false;
        }

        if ($path === ':memory:') {
            return app()->environment('testing');
        }

        return is_file($path) && is_readable($path) && is_writable($path);
    }

    public static function canonicalPath(): ?string
    {
        $connection = config('database.connections.'.self::CONNECTION);

        if (! is_array($connection) || ($connection['driver'] ?? null) !== 'sqlite') {
            return null;
        }

        $database = $connection['database'] ?? null;

        if (! is_string($database) || trim($database) === '' || $database !== trim($database)) {
            return null;
        }

        if ($database === ':memory:') {
            return app()->environment('testing') ? ':memory:' : null;
        }

        if (! str_starts_with(str_replace('\\', '/', $database), '/')) {
            return null;
        }

        $canonical = PrivatePath::privateFileOrNew($database);

        if ($canonical === null) {
            return null;
        }

        $default = self::defaultCanonicalPath();

        if ($default !== null && $default !== ':memory:' && $canonical === $default) {
            return null;
        }

        return $canonical;
    }

    private static function defaultCanonicalPath(): ?string
    {
        $name = config('database.default');

        if (! is_string($name) || $name === self::CONNECTION) {
            return null;
        }

        $connection = config('database.connections.'.$name);

        if (! is_array($connection)) {
            return null;
        }

        $database = $connection['database'] ?? null;

        if (! is_string($database) || trim($database) === '') {
            return null;
        }

        if ($database === ':memory:') {
            return ':memory:';
        }

        if (! str_starts_with(str_replace('\\', '/', $database), '/')) {
            return null;
        }

        return PrivatePath::privateFileOrNew($database);
    }
}
