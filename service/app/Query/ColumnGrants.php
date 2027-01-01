<?php

namespace App\Query;

use RuntimeException;

/** Verify the complete SHOW GRANTS result against the configured privilege boundary. */
final class ColumnGrants
{
    private const IDENTIFIER = '(?:\x60[A-Za-z0-9_]+\x60|[A-Za-z0-9_]+)';

    public static function verify(ReaderProfile $profile, #[\SensitiveParameter] iterable $grants): void
    {
        $remaining = [];
        if ($profile->grantMode === 'schema' && $profile->analytics) {
            foreach ($profile->schemas() as $schema) {
                // At database scope even quoted underscores are wildcards. Compare the
                // exact escaped pattern instead of stripping arbitrary backslashes.
                $remaining[str_replace('_', '\\_', $schema)] = true;
            }
        } elseif ($profile->grantMode === 'columns') {
            foreach ($profile->columns as $key => $columns) {
                $physical = implode('.', $profile->relation($key));
                $remaining[$physical] = $columns;
            }
        } else {
            throw new RuntimeException;
        }
        $usage = false;
        $account = self::accountPart($profile->user).'@'.self::accountPart($profile->accountHost);
        $require = $profile->tls() ? ' REQUIRE SSL' : '';
        $id = self::IDENTIFIER;
        foreach ($grants as $line) {
            if (! $usage && preg_match("/\AGRANT USAGE ON \*\.\* TO {$account}(?: IDENTIFIED BY PASSWORD '\*[A-F0-9]{40}')?{$require}\z/", $line)) {
                $usage = true;

                continue;
            }
            if ($profile->grantMode === 'schema') {
                if (! preg_match("/\AGRANT SELECT ON (?:\x60([^\x60]+)\x60|([A-Za-z0-9]+))\.\* TO {$account}\z/", $line, $parts, PREG_UNMATCHED_AS_NULL)) {
                    throw new RuntimeException;
                }
                $pattern = $parts[1] ?? $parts[2];
                if (! isset($remaining[$pattern])) {
                    throw new RuntimeException;
                }
                unset($remaining[$pattern]);

                continue;
            }
            // Match schema and table as distinct components. Never strip quotes
            // from a qualified name before identifying its boundaries.
            if (! preg_match("/\AGRANT SELECT\s*\(([\x60a-zA-Z0-9_, ]+)\) ON ($id)\.($id) TO {$account}\z/", $line, $parts)) {
                throw new RuntimeException;
            }
            $relation = trim($parts[2], "\x60").'.'.trim($parts[3], "\x60");
            if (! isset($remaining[$relation])) {
                throw new RuntimeException;
            }
            $actual = [];
            foreach (explode(',', $parts[1]) as $column) {
                $column = trim($column);
                if (! preg_match("/\A{$id}\z/", $column)) {
                    throw new RuntimeException;
                }
                $actual[] = trim($column, "\x60");
            }
            sort($actual, SORT_STRING);
            sort($remaining[$relation], SORT_STRING);
            if ($actual !== $remaining[$relation]) {
                throw new RuntimeException;
            }
            unset($remaining[$relation]);
        }
        if (! $usage || $remaining) {
            throw new RuntimeException;
        }
    }

    private static function accountPart(string $value): string
    {
        $name = preg_quote($value, '/');

        return "(?:\x60{$name}\x60|{$name})";
    }
}
