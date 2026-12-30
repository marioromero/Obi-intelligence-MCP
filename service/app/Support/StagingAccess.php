<?php

namespace App\Support;

final class StagingAccess
{
    /**
     * Configured SHA-256 token digests. Any malformed entry makes the whole
     * configuration fail closed so a typo never silently enables access.
     *
     * @return list<string>
     */
    public static function tokenHashes(): array
    {
        $hashes = config('obi.staging.token_hashes', []);

        if (! is_array($hashes) || $hashes === []) {
            return [];
        }

        $valid = [];

        foreach ($hashes as $hash) {
            if (! is_string($hash) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
                return [];
            }

            $valid[] = $hash;
        }

        return array_values(array_unique($valid));
    }

    public static function enabled(): bool
    {
        return (bool) config('obi.staging.enabled', false);
    }

    public static function configured(): bool
    {
        return self::enabled() && self::tokenHashes() !== [];
    }

    public static function accepts(?string $token): bool
    {
        if (! is_string($token) || $token === '') {
            return false;
        }

        $presented = hash('sha256', $token);

        foreach (self::tokenHashes() as $expected) {
            if (hash_equals($expected, $presented)) {
                return true;
            }
        }

        return false;
    }
}
