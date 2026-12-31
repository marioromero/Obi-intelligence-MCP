<?php

namespace App\Context;

use DateTimeZone;
use InvalidArgumentException;
use stdClass;

final class Metadata
{
    public const MAX_BYTES = 131072;

    private static function check(bool $ok): void
    {
        if (! $ok) {
            throw new InvalidArgumentException('INVALID_CONTEXT');
        }
    }

    private static function fields(stdClass $item, string $keys): void
    {
        $expected = explode(' ', $keys);
        self::check(count((array) $item) === count($expected) && ! array_diff($expected, array_keys((array) $item)));
    }

    private static function items(array $items, int $max = 64, int $min = 0): array
    {
        self::check(count($items) >= $min && count($items) <= $max);

        return $items;
    }

    private static function identifier(mixed $id): void
    {
        self::check(is_string($id) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $id)
            && ! preg_match('/(?:^|_)(?:password|secret|token|dsn|host|api_key|credential|passwd|credentials|hostname|private_key|endpoint_ref|credential_ref)(?:_|$)/', $id));
    }

    private static function prose(mixed $value): void
    {
        // Only short, plain descriptions. Never interpret these as expressions.
        self::check(is_string($value) && trim($value) !== '' && strlen($value) <= 512
            && preg_match('/\A[\p{L}\p{M}0-9 ,%]+\z/u', $value)
            && ! preg_match('/\b(?:select|insert|update|delete|merge|alter|drop|create|truncate|grant|revoke|execute|call|union|show|describe|load|replace|attach|pragma|commit|rollback|begin|rename|prepare|shutdown|flush|set|use|explain|start|lock|unlock|handler|kill|values|with|sleep|password|passwd|credentials?|secrets?|bearer|token|host|hostname|localhost|dsn|mysql|mariadb|https?|contraseña|clave|secreto)\b|[a-z0-9]{40}/iu', $value));
    }

    public static function parse(string $json, array $allowlist): stdClass
    {
        self::check(strlen($json) <= self::MAX_BYTES);
        $doc = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        // Native decoding collapses duplicate keys. Compare structural colon counts.
        $members = static fn (string $s) => substr_count(preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $s), ':');
        self::check($members($json) === $members(json_encode($doc, JSON_THROW_ON_ERROR)));
        self::fields($doc, 'schema language dialect currency timezone tables relationships metrics states dates include exclude limitations unverified');
        self::check($doc->schema === 1 && $doc->dialect === 'mariadb'
            && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/', $doc->language)
            && preg_match('/\A[A-Z]{3}\z/', $doc->currency)
            && in_array($doc->timezone, DateTimeZone::listIdentifiers(), true));
        $columns = self::structure($doc, $allowlist);
        self::semantics($doc, $columns);

        return $doc;
    }

    private static function structure(stdClass $doc, array $allowlist): array
    {
        $tables = $columns = $primary = [];
        foreach (self::items($doc->tables, 32, 1) as $table) {
            self::fields($table, 'name kind label definition key columns');
            self::identifier($table->name);
            self::identifier($table->key);
            self::prose($table->label);
            self::prose($table->definition);
            self::check(in_array($table->name, $allowlist, true) && ! isset($tables[$table->name]) && in_array($table->kind, ['table', 'view'], true));
            $tables[$table->name] = true;
            foreach (self::items($table->columns, 64, 1) as $col) {
                self::fields($col, 'name type nullable label');
                self::identifier($col->name);
                self::prose($col->label);
                $ref = $table->name.'.'.$col->name;
                self::check(! isset($columns[$ref]) && is_bool($col->nullable)
                    && in_array($col->type, ['integer', 'decimal', 'string', 'boolean', 'date', 'datetime'], true));
                $columns[$ref] = $col;
            }
            $pk = $table->name.'.'.$table->key;
            self::check(isset($columns[$pk]) && ! $columns[$pk]->nullable);
            $primary[$pk] = true;
        }
        $seen = [];
        foreach (self::items($doc->relationships) as $rel) {
            self::fields($rel, 'from to cardinality');
            self::check(isset($columns[$rel->from], $primary[$rel->to]) && $rel->from !== $rel->to
                && $columns[$rel->from]->type === $columns[$rel->to]->type
                && ! isset($seen[$rel->from]) && in_array($rel->cardinality, ['many-to-one', 'one-to-one'], true));
            $seen[$rel->from] = true;
        }

        return $columns;
    }

    private static function semantics(stdClass $doc, array $columns): void
    {
        $seen = [];
        foreach (self::items($doc->metrics) as $metric) {
            self::fields($metric, 'name definition formula columns');
            self::identifier($metric->name);
            self::prose($metric->definition);
            self::prose($metric->formula);
            self::check(! isset($seen[$metric->name]));
            $seen[$metric->name] = true;
            $refs = [];
            foreach (self::items($metric->columns, 32, 1) as $ref) {
                self::check(isset($columns[$ref]) && ! isset($refs[$ref]));
                $refs[$ref] = true;
            }
        }
        $seen = [];
        foreach (self::items($doc->states) as $state) {
            self::fields($state, 'column code definition');
            self::identifier($state->code);
            self::prose($state->definition);
            self::check(isset($columns[$state->column]) && ! isset($seen[$state->column][$state->code]));
            $seen[$state->column][$state->code] = true;
        }
        $seen = [];
        foreach (self::items($doc->dates) as $date) {
            self::fields($date, 'column definition');
            self::prose($date->definition);
            self::check(in_array($columns[$date->column]->type ?? null, ['date', 'datetime'], true) && ! isset($seen[$date->column]));
            $seen[$date->column] = true;
        }
        foreach (['include', 'exclude', 'limitations', 'unverified'] as $key) {
            $seen = [];
            foreach (self::items($doc->$key, 32) as $note) {
                self::prose($note);
                self::check(! isset($seen[$note]));
                $seen[$note] = true;
            }
        }
    }
}
