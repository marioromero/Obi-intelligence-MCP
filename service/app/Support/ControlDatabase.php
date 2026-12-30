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
        $connection = config('database.connections.'.self::CONNECTION);

        if (! is_array($connection) || ($connection['driver'] ?? null) !== 'sqlite') {
            return false;
        }

        $database = $connection['database'] ?? null;

        if (! is_string($database) || trim($database) === '') {
            return false;
        }

        if ($database === ':memory:') {
            return app()->environment('testing');
        }

        if (! str_starts_with($database, '/') || is_dir($database)) {
            return false;
        }

        $publicPath = rtrim(str_replace('\\', '/', public_path()), '/').'/';
        $normalized = str_replace('\\', '/', $database);

        if ($normalized === rtrim($publicPath, '/') || str_starts_with($normalized, $publicPath)) {
            return false;
        }

        $default = config('database.connections.'.config('database.default').'.database');

        if (is_string($default) && $default === $database) {
            return false;
        }

        return true;
    }

    public static function ready(): bool
    {
        if (! self::configured()) {
            return false;
        }

        $database = config('database.connections.'.self::CONNECTION.'.database');

        if ($database === ':memory:') {
            return app()->environment('testing');
        }

        return is_file($database) && is_readable($database) && is_writable($database);
    }
}
