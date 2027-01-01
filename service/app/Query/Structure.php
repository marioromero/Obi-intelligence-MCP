<?php

namespace App\Query;

use App\Context\Metadata;
use PDO;
use RuntimeException;

final class Structure
{
    public static function inspect(PDO $pdo, ReaderProfile $profile): array
    {
        if ($profile->analytics) {
            return self::inspectAnalytics($pdo, $profile);
        }

        $stmt = $pdo->prepare("SELECT c.COLUMN_NAME,c.DATA_TYPE,c.IS_NULLABLE,c.CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
            ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND BINARY c.TABLE_NAME=? AND t.TABLE_TYPE='BASE TABLE'
            AND t.ENGINE='InnoDB' AND c.EXTRA IN ('','auto_increment') ORDER BY c.ORDINAL_POSITION");
        $tables = [];
        foreach ($profile->columns as $table => $names) {
            $stmt->execute([$table]);
            $columns = [];
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                [$name,$type,$nullable,$size] = $row;
                if (! in_array($name, $names, true) || $size > 1024) {
                    throw new RuntimeException;
                }
                $columns[] = ['name' => $name, 'type' => match ($type) {
                    'int','bigint','smallint','tinyint','mediumint' => 'integer',
                    'decimal' => 'decimal','date' => 'date','datetime' => 'datetime',
                    'varchar','char' => 'string',default => throw new RuntimeException,
                }, 'nullable' => $nullable === 'YES', 'label' => 'Unverified'];
            }
            $stmt->closeCursor();
            if (array_column($columns, 'name') !== $names) {
                throw new RuntimeException;
            }
            $tables[] = ['name' => $table, 'kind' => 'table', 'label' => 'Unverified', 'definition' => 'Unverified', 'key' => null, 'columns' => $columns];
        }

        return $tables;
    }

    /**
     * Inspect only named relations, one metadata query per schema. No sample rows,
     * view definitions, default expressions or comments enter the catalog.
     */
    private static function inspectAnalytics(PDO $pdo, ReaderProfile $profile): array
    {
        $schemas = [];
        foreach ($profile->columns as $relation => $names) {
            [$schema, $table] = $profile->relation($relation);
            $schemas[$schema][$table] = $relation;
        }

        $kinds = $fields = [];
        foreach ($schemas as $schema => $relations) {
            $placeholders = implode(',', array_fill(0, count($relations), '?'));
            $stmt = $pdo->prepare("SELECT c.TABLE_SCHEMA, c.TABLE_NAME, t.TABLE_TYPE, c.COLUMN_NAME,
                    c.DATA_TYPE, c.COLUMN_TYPE, c.IS_NULLABLE,
                    CASE WHEN c.DATA_TYPE = 'longtext' THEN EXISTS (
                        SELECT 1 FROM information_schema.CHECK_CONSTRAINTS ck
                        WHERE ck.CONSTRAINT_SCHEMA = BINARY c.TABLE_SCHEMA AND ck.TABLE_NAME = BINARY c.TABLE_NAME
                        AND LOWER(ck.CHECK_CLAUSE) = CONCAT('json_valid(\x60', LOWER(c.COLUMN_NAME), '\x60)')
                    ) ELSE 0 END
                FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
                    ON t.TABLE_SCHEMA = BINARY c.TABLE_SCHEMA AND t.TABLE_NAME = BINARY c.TABLE_NAME
                WHERE c.TABLE_SCHEMA = ? AND c.TABLE_NAME IN ($placeholders)
                ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION");
            $stmt->execute([$schema, ...array_keys($relations)]);
            try {
                while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                    [$db, $table, $kind, $column, $type, $physical, $nullable, $json] = $row;
                    $relation = $relations[$table] ?? null;
                    if ($db !== $schema || ! $relation || isset($fields[$relation][$column])
                        || ! in_array($nullable, ['YES', 'NO'], true) || ! is_string($physical) || $physical === '') {
                        throw new RuntimeException;
                    }
                    // A schema reader sees other physical fields, including types outside the catalog.
                    if ($profile->grantMode === 'schema' && ! in_array($column, $profile->columns[$relation], true)) {
                        continue;
                    }
                    $kinds[$relation] = match ($kind) {
                        'BASE TABLE', 'SYSTEM VERSIONED' => 'table',
                        'VIEW' => 'view',
                        default => throw new RuntimeException,
                    };
                    $fields[$relation][$column] = [
                        'name' => $column,
                        'type' => self::semanticType($type, $physical, (bool) $json || isset($profile->jsonColumns[$relation.'.'.$column])),
                        'physical_type' => $physical,
                        'nullable' => $nullable === 'YES',
                        'label' => 'Unverified',
                    ];
                }
            } finally {
                $stmt->closeCursor();
            }
        }

        $tables = [];
        foreach ($profile->columns as $relation => $names) {
            $available = $fields[$relation] ?? [];
            if (count($available) !== count($names) || array_diff($names, array_keys($available))) {
                throw new RuntimeException('CONTEXT_STALE');
            }
            // The profile controls output order, even when the physical ordinals differ.
            $columns = array_map(static fn ($name) => $available[$name], $names);
            $tables[] = ['name' => $relation, 'kind' => $kinds[$relation], 'label' => 'Unverified', 'definition' => 'Unverified', 'key' => null, 'columns' => $columns];
        }

        return $tables;
    }

    private static function semanticType(string $type, string $physical, bool $json): string
    {
        if ($json && ! in_array($type, ['tinytext', 'text', 'mediumtext', 'longtext', 'json'], true)) {
            throw new RuntimeException;
        }

        return match ($type) {
            'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'year' => 'integer',
            'decimal', 'date', 'datetime', 'timestamp', 'time', 'enum', 'json' => $type,
            'bool', 'boolean' => 'boolean',
            'bit' => $physical === 'bit(1)' ? 'boolean' : throw new RuntimeException,
            'float', 'double', 'real' => 'float',
            'varchar', 'char', 'set', 'uuid', 'inet4', 'inet6' => 'string',
            'text', 'tinytext', 'mediumtext', 'longtext' => $json ? 'json' : 'text',
            default => throw new RuntimeException,
        };
    }

    public static function candidate(array $tables, ReaderProfile $profile, string $language, string $currency, string $timezone): string
    {
        $doc = ['schema' => 1, 'dialect' => 'mariadb', 'tables' => $tables, 'language' => $language, 'currency' => $currency, 'timezone' => $timezone,
            'relationships' => [], 'metrics' => [], 'states' => [], 'dates' => [], 'include' => [], 'exclude' => [], 'limitations' => ['Structural export only'],
            'unverified' => ['All business definitions, keys and relationships require operator review']];
        if ($profile->analytics) {
            $doc['schema'] = 2;
            $doc['topics'] = [];
            $doc['limitations'][] = 'MariaDB session uses UTC for TIMESTAMP. DATE and DATETIME values are returned as stored.';
            $doc['unverified'][] = 'Verify civil time conventions, JSON semantics and business codes against the source.';
        }
        $json = json_encode($doc, JSON_THROW_ON_ERROR);
        Metadata::parse($json, $profile->limits['allowlist']);

        return $json;
    }
}
