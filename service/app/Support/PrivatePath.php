<?php

namespace App\Support;

final class PrivatePath
{
    public static function normalize(string $path): ?string
    {
        if ($path === '' || str_contains($path, "\0")) {
            return null;
        }

        $path = str_replace('\\', '/', $path);

        if (! str_starts_with($path, '/')) {
            return null;
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }

                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return '/'.implode('/', $segments);
    }

    /**
     * @return list<string>
     */
    public static function publicRoots(): array
    {
        $roots = [];

        $lexical = self::normalize(public_path());

        if ($lexical !== null) {
            $roots[] = $lexical;
        }

        $real = realpath(public_path());

        if (is_string($real)) {
            $normalized = self::normalize($real);

            if ($normalized !== null) {
                $roots[] = $normalized;
            }
        }

        return array_values(array_unique($roots));
    }

    public static function isWithinPublic(string ...$paths): bool
    {
        $roots = self::publicRoots();

        foreach ($paths as $path) {
            $normalized = self::normalize($path);

            if ($normalized === null) {
                return true;
            }

            foreach ($roots as $root) {
                if ($normalized === $root
                    || str_starts_with($normalized, $root === '/' ? '/' : $root.'/')) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function privateDirectory(string $path): ?string
    {
        $lexical = self::normalize($path);

        if ($lexical === null || ! is_dir($path) || self::isWithinPublic($lexical)) {
            return null;
        }

        $real = realpath($path);

        if (! is_string($real) || ! is_dir($real)) {
            return null;
        }

        $canonical = self::normalize($real);

        if ($canonical === null || self::isWithinPublic($canonical)) {
            return null;
        }

        return $canonical;
    }

    public static function privateFileOrNew(string $path): ?string
    {
        $lexical = self::normalize($path);

        if ($lexical === null || self::isWithinPublic($lexical)) {
            return null;
        }

        if (is_dir($path)) {
            return null;
        }

        if (is_link($path) && ! file_exists($path)) {
            return null;
        }

        if (file_exists($path)) {
            if (! is_file($path)) {
                return null;
            }

            $real = realpath($path);

            if (! is_string($real) || ! is_file($real)) {
                return null;
            }

            $canonical = self::normalize($real);

            if ($canonical === null || self::isWithinPublic($canonical)) {
                return null;
            }

            return $canonical;
        }

        $parent = dirname($path);
        $base = basename($path);

        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }

        $parentCanonical = self::privateDirectory($parent);

        if ($parentCanonical === null) {
            return null;
        }

        $candidate = ($parentCanonical === '/' ? '' : $parentCanonical).'/'.$base;

        if (self::isWithinPublic($candidate)) {
            return null;
        }

        return $candidate;
    }

    public static function privateFileWithin(string $path, string $directory): ?string
    {
        $lexical = self::normalize($path);

        if ($lexical === null || self::isWithinPublic($lexical)) {
            return null;
        }

        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $real = realpath($path);

        if (! is_string($real) || ! is_file($real)) {
            return null;
        }

        $canonical = self::normalize($real);

        if ($canonical === null || self::isWithinPublic($canonical)) {
            return null;
        }

        $dir = rtrim($directory, '/');
        $prefix = $dir === '' ? '/' : $dir.'/';

        if (! str_starts_with($canonical, $prefix)) {
            return null;
        }

        return $canonical;
    }
}
