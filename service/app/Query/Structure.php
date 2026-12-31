<?php

namespace App\Query;

use App\Context\Metadata;
use PDO;
use RuntimeException;

final class Structure
{
    public static function inspect(PDO $pdo, ReaderProfile $profile): array
    {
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

    public static function candidate(array $tables, ReaderProfile $profile, string $language, string $currency, string $timezone): string
    {
        $doc = ['schema' => 1, 'dialect' => 'mariadb', 'tables' => $tables, 'language' => $language, 'currency' => $currency, 'timezone' => $timezone,
            'relationships' => [], 'metrics' => [], 'states' => [], 'dates' => [], 'include' => [], 'exclude' => [], 'limitations' => ['Structural export only'],
            'unverified' => ['All business definitions, keys and relationships require operator review']];
        $json = json_encode($doc, JSON_THROW_ON_ERROR);
        Metadata::parse($json, $profile->limits['allowlist']);

        return $json;
    }
}
