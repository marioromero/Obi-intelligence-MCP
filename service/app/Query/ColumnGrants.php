<?php

namespace App\Query;

use RuntimeException;

/** Compare the complete SHOW GRANTS result with the dedicated reader's physical columns. */
final class ColumnGrants
{
    private const IDENTIFIER = '(?:\x60[A-Za-z0-9_]+\x60|[A-Za-z0-9_]+)';

    public static function verify(ReaderProfile $profile, #[\SensitiveParameter] iterable $grants): void
    {
        $remaining = [];
        foreach ($profile->columns as $key => $columns) {
            $physical = implode('.', $profile->relation($key));
            $remaining[$physical] = $columns;
        }
        $usage = false;
        $account = self::accountPart($profile->user).'@'.self::accountPart($profile->accountHost);
        $require = $profile->tls() ? ' REQUIRE SSL' : '';
        $id = self::IDENTIFIER;
        foreach ($grants as $line) {
            if (! $usage && preg_match("/\AGRANT USAGE ON \*\.\* TO {$account}(?: IDENTIFIED BY PASSWORD '[*A-F0-9]{41}')?{$require}\z/", $line)) {
                $usage = true;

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
