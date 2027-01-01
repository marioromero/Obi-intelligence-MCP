<?php

namespace App\Context;

use App\Support\PrivatePath;
use RuntimeException;

final class PrivateImport
{
    public static function directory(): string
    {
        clearstatcache(true);
        $dir = config('context.directory');
        if (! is_string($dir) || $dir === '/' || ! str_starts_with($dir, '/') || $dir !== PrivatePath::privateDirectory($dir)
            || (fileperms($dir) & 0077) !== 0
            || preg_match('~/(public_html|www|htdocs|public)(/|$)~i', $dir)) {
            throw new RuntimeException;
        }
        $roots = config('context.web_roots');
        if (! is_array($roots) || ! array_is_list($roots) || (! app()->environment('testing') && $roots === [])) {
            throw new RuntimeException;
        }
        foreach ([dirname(base_path()), public_path(), ...$roots] as $root) {
            if (! is_string($root) || trim($root) !== $root || ! str_starts_with($root, '/')
                || preg_match('/[[:cntrl:]]/', $root) || ! is_dir($root)) {
                throw new RuntimeException;
            }
            foreach ([PrivatePath::normalize($root), realpath($root)] as $path) {
                if (! $path || str_starts_with($dir.'/', rtrim($path, '/').'/')
                    || str_starts_with($path.'/', $dir.'/')) {
                    throw new RuntimeException;
                }
            }
        }

        return $dir;
    }

    public static function read(string $name): string
    {
        if (! preg_match('/\A[a-zA-Z0-9_-]{1,80}\.json\z/', $name)) {
            throw new RuntimeException;
        }
        $dir = self::directory();
        $path = $dir.'/'.$name;
        $stat = @lstat($path);
        if (! $stat || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1
            || $stat['size'] > Metadata::DOCUMENT_BYTES || $path !== PrivatePath::privateFileWithin($path, $dir)) {
            throw new RuntimeException;
        }
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            throw new RuntimeException;
        }
        try {
            $opened = fstat($handle);
            foreach (['dev', 'ino', 'mode', 'nlink', 'size'] as $key) {
                if ($opened[$key] !== $stat[$key]) {
                    throw new RuntimeException;
                }
            }
            $json = stream_get_contents($handle, Metadata::DOCUMENT_BYTES + 1);
            if (! is_string($json) || strlen($json) !== $stat['size']) {
                throw new RuntimeException;
            }

            return $json;
        } finally {
            fclose($handle);
        }
    }
}
