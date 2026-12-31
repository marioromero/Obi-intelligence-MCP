<?php

namespace App\Context;

use App\Pilot\PilotMode;
use App\Pilot\Retail;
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
        self::check(is_string($id) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $id)
            && ! preg_match('/(?:^|_)(?:password|secret|token|dsn|host|api_key|credential|passwd|credentials|hostname|private_key|endpoint_ref|credential_ref)(?:_|$)/i', $id));
    }

    private static function prose(mixed $value): void
    {
        // Screening for accidental payloads only. Descriptions never confer permissions.
        self::check(is_string($value) && strlen($value) <= 512 && preg_match('/\S/u', $value)
            && preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $value) === 0);
        $patterns = [
            '~\b(?:[a-z][a-z0-9+.-]*://|(?:mysql|mariadb|pgsql|sqlite|odbc|jdbc|mailto|data|file):|localhost\b)|\b(?:[a-z0-9-]+\.)+[a-z]{2,}\b|\b(?:\d{1,3}\.){3}\d{1,3}\b~iu',
            '/\b(?:password|passwd|credentials?|secrets?|bearer|token|host|hostname|dsn|contraseña|secreto|api[_ -]?key|private[_ -]?key)\b|\b(?:pwd|user|uid|clave|port)\s*[:=]|[a-z0-9]{40}/iu',
            '~(?:^|;)\s*(?:select\b|use\s+[a-z_]\w*\s*;?\z|set\s+\w+\s*=|show\s+(?:tables|databases)\b)~iu',
            '~(?:/\*|--)|\b(?:select\s+(?:distinct\s+)?(?:\*|\d|[a-z_]\w*\s*\(|[\'"\x60(]|.+?\s+from\b)|(?:insert|replace)\s+into|update\s+\S+\s+set|delete\s+from|(?:drop|alter|create|truncate)\s+(?:table|database|view|index|schema|procedure)|truncate\s+\w+|execute\s+\w+|union\s+select|load\s+data|call\s+\w+\s*\(|set\s+@|grant\s+.+\s+on\b)~iu',
        ];
        foreach ($patterns as $pattern) {
            self::check(preg_match($pattern, $value) === 0);
        }
    }

    private static function stateCode(mixed $code, string $type): void
    {
        self::check(match ($type) {
            'integer' => is_int($code),
            'boolean' => is_bool($code),
            'string' => is_string($code) && strlen($code) <= 64 && trim($code) === $code
                && preg_match('/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} _-]*\z/u', $code),
            default => false,
        });
        if (is_string($code)) {
            self::prose($code);
        }
    }

    public static function parse(string $json, array $allowlist): stdClass
    {
        self::check(strlen($json) <= self::MAX_BYTES);
        $doc = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        // Native decoding collapses duplicate keys. Compare structural colon counts.
        $members = static fn (string $s) => substr_count(preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $s), ':');
        self::check($members($json) === $members(json_encode($doc, JSON_THROW_ON_ERROR)));
        self::fields($doc, 'schema language dialect currency timezone tables relationships metrics states dates include exclude limitations unverified');
        self::check($doc->schema === 1 && ($doc->dialect === 'mariadb'
            || ($doc->dialect === 'sqlite' && PilotMode::memory() && $json === Retail::memoryDocument()))
            && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/', $doc->language)
            && preg_match('/\A[A-Z]{3}\z/', $doc->currency)
            && in_array($doc->timezone, DateTimeZone::listIdentifiers(), true));
        $columns = self::structure($doc, $allowlist);
        self::semantics($doc, $columns);

        return $doc;
    }

    private static function structure(stdClass $doc, array $allowlist): array
    {
        $columns = $primary = [];
        foreach (self::items($doc->tables, 100, 1) as $table) {
            self::fields($table, 'name kind label definition key columns');
            self::identifier($table->name);
            self::prose($table->label);
            self::prose($table->definition);
            self::check(in_array($table->name, $allowlist, true) && ! array_key_exists($table->name, $primary) && in_array($table->kind, ['table', 'view'], true));
            $primary[$table->name] = $table->key;
            foreach (self::items($table->columns, 64, 1) as $col) {
                self::fields($col, 'name type nullable label');
                self::identifier($col->name);
                self::prose($col->label);
                $ref = $table->name.'.'.$col->name;
                self::check(! isset($columns[$ref]) && is_bool($col->nullable)
                    && in_array($col->type, ['integer', 'decimal', 'string', 'boolean', 'date', 'datetime'], true));
                $columns[$ref] = $col;
            }
            if ($table->key !== null) {
                $keys = [];
                foreach (self::items($table->key, 64, 1) as $key) {
                    self::identifier($key);
                    $ref = $table->name.'.'.$key;
                    self::check(isset($columns[$ref]) && ! $columns[$ref]->nullable && ! isset($keys[$key]));
                    $keys[$key] = true;
                }
            }
        }
        $seen = [];
        foreach (self::items($doc->relationships, 100) as $rel) {
            self::fields($rel, 'from to cardinality');
            [$origin, $left] = self::side($rel->from, $columns);
            [$target, $right] = self::side($rel->to, $columns);
            self::check(count($left) === count($right) && $rel->from !== $rel->to
                && in_array($rel->cardinality, ['many-to-one', 'one-to-one', 'unknown'], true));
            if ($rel->cardinality !== 'unknown') {
                self::check($right === $primary[$target]);
                if ($rel->cardinality === 'one-to-one') {
                    self::check($left === $primary[$origin]);
                }
            }
            $pairs = [];
            foreach ($rel->from as $i => $ref) {
                self::check($columns[$ref]->type === $columns[$rel->to[$i]]->type);
                $pairs[$ref] = $rel->to[$i];
            }
            ksort($pairs);
            $signature = json_encode($pairs, JSON_THROW_ON_ERROR);
            self::check(! isset($seen[$signature]));
            $seen[$signature] = true;
        }

        return $columns;
    }

    private static function side(array $references, array $columns): array
    {
        $table = null;
        $names = [];
        foreach (self::items($references, 64, 1) as $ref) {
            self::check(is_string($ref) && isset($columns[$ref]));
            [$name, $column] = explode('.', $ref);
            $table ??= $name;
            self::check($table === $name && ! isset($names[$column]));
            $names[$column] = true;
        }

        return [$table, array_keys($names)];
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
            self::check(isset($columns[$state->column]));
            self::stateCode($state->code, $columns[$state->column]->type);
            self::prose($state->definition);
            self::check(! isset($seen[$state->column][$state->code]));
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
