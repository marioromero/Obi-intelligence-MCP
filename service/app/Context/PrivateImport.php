<?php

namespace App\Context;

use App\Support\PrivatePath;
use RuntimeException;

final class PrivateImport
{
    public static function read(string $name): string
    {
        clearstatcache(true);
        $dir = config('context.directory');
        if (! is_string($dir) || $dir === '/' || ! str_starts_with($dir, '/') || $dir !== PrivatePath::privateDirectory($dir)
            || (fileperms($dir) & 0077) !== 0 || ! preg_match('/\A[a-zA-Z0-9_-]{1,80}\.json\z/', $name)
            || preg_match('~/(public_html|www|htdocs|public)(/|$)~i', $dir)) {
            throw new RuntimeException;
        }
        foreach ([dirname(base_path()), public_path(), ...config('context.web_roots')] as $root) {
            $real = realpath($root);
            if (! $real || $dir === $real || str_starts_with($dir, rtrim($real, '/').'/')) {
                throw new RuntimeException;
            }
        }
        $path = $dir.'/'.$name;
        $stat = @lstat($path);
        if (! $stat || ($stat['mode'] & 0170077) !== 0100000 || $stat['nlink'] !== 1
            || $stat['size'] > Metadata::MAX_BYTES || $path !== PrivatePath::privateFileWithin($path, $dir)) {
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
            $json = stream_get_contents($handle, Metadata::MAX_BYTES + 1);
            if (! is_string($json) || strlen($json) !== $stat['size']) {
                throw new RuntimeException;
            }

            return $json;
        } finally {
            fclose($handle);
        }
    }
}
