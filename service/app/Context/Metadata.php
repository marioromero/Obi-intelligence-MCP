<?php

namespace App\Context;

use App\Pilot\PilotMode;
use App\Pilot\Retail;
use App\Query\AnalyticGuard;
use DateTimeZone;
use InvalidArgumentException;
use stdClass;

final class Metadata
{
    public const MAX_BYTES = 131072;

    public const DOCUMENT_BYTES = 8388608;

    public static function safeName(string $name): bool
    {
        if (preg_match('/\A(?:ai_token_usages|(?:input|output|total|completion|prompt|cached|reasoning)_tokens)\z/i', $name)) {
            return true;
        }

        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $name) === 1
            && ! preg_match('/(?:password|passwd|passphrase|secret|token|credential|api_?key|private_?key|access_?key|auth_?key|connection_?string|(?:^|_)(?:pass|pwd|hash|dsn|host|hostname|endpoint_ref|session_id|salt|clave|contrasena)(?:_|$))/i', $name);
    }

    private static function description(mixed $text, int $max = 8192): void
    {
        self::check(is_string($text) && strlen($text) <= $max && preg_match('/\S/u', $text)
            && ! preg_match('/[\x00-\x08\x0b-\x1f\x7f]/u', $text)
            && ! preg_match('~(?:[a-z]+://|bearer\s+|(?:password|secret|api_key|token|dsn|pwd|clave|credential)\s*[:=]|-----BEGIN .*KEY|(?:mysql|mariadb|pgsql|sqlite):host=)~i', $text));
    }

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
        self::check(strlen($json) <= self::DOCUMENT_BYTES);
        $doc = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        // Native decoding collapses duplicate keys. Compare structural colon counts.
        $members = static fn (string $s) => substr_count(preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $s), ':');
        self::check($members($json) === $members(json_encode($doc, JSON_THROW_ON_ERROR)));
        $v2 = ($doc->schema ?? null) === 2;
        self::check($v2 || strlen($json) <= self::MAX_BYTES);
        self::fields($doc, 'schema language dialect currency timezone tables relationships metrics states dates include exclude limitations unverified'.($v2 ? ' topics' : ''));
        self::check(($v2 || $doc->schema === 1) && ($doc->dialect === 'mariadb'
            || (! $v2 && $doc->dialect === 'sqlite' && PilotMode::memory() && $json === Retail::memoryDocument()))
            && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/', $doc->language)
            && preg_match('/\A[A-Z]{3}\z/', $doc->currency)
            && in_array($doc->timezone, DateTimeZone::listIdentifiers(), true));
        $columns = self::structure($doc, $allowlist);
        self::semantics($doc, $columns);
        if ($v2) {
            self::topics($doc);
        }

        return $doc;
    }

    private static function structure(stdClass $doc, array $allowlist): array
    {
        $v2 = $doc->schema === 2;
        $columns = $primary = [];
        foreach (self::items($doc->tables, $v2 ? 1024 : 100, 1) as $table) {
            self::fields($table, 'name kind label definition key columns');
            if ($v2) {
                self::check(is_string($table->name));
                $parts = explode('.', $table->name);
                self::check(count($parts) <= 2);
                foreach ($parts as $part) {
                    self::check(self::safeName($part));
                }
                self::check(! in_array(strtolower($parts[0]), ['mysql', 'information_schema', 'sys', 'performance_schema'], true));
            } else {
                self::identifier($table->name);
            }
            $v2 ? self::description($table->label) : self::prose($table->label);
            $v2 ? self::description($table->definition) : self::prose($table->definition);
            self::check(in_array($table->name, $allowlist, true) && ! array_key_exists($table->name, $primary) && in_array($table->kind, ['table', 'view'], true));
            $primary[$table->name] = $table->key;
            foreach (self::items($table->columns, $v2 ? 4096 : 64, 1) as $col) {
                self::fields($col, 'name type nullable label'.($v2 ? ' physical_type' : ''));
                if ($v2) {
                    self::check(self::safeName($col->name));
                    self::description($col->physical_type, 16384);
                }
                self::identifier($col->name);
                $v2 ? self::description($col->label) : self::prose($col->label);
                $ref = $table->name.'.'.$col->name;
                self::check(! isset($columns[$ref]) && is_bool($col->nullable)
                    && (in_array($col->type, ['integer', 'decimal', 'string', 'boolean', 'date', 'datetime'], true) || ($v2 && in_array($col->type, ['timestamp', 'time', 'float', 'enum', 'json', 'text'], true))));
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
        foreach (self::items($doc->relationships, $v2 ? 8192 : 100) as $rel) {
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
            $dot = strrpos($ref, '.');
            $name = substr($ref, 0, $dot);
            $column = substr($ref, $dot + 1);
            $table ??= $name;
            self::check($table === $name && ! isset($names[$column]));
            $names[$column] = true;
        }

        return [$table, array_keys($names)];
    }

    private static function semantics(stdClass $doc, array $columns): void
    {
        $v2 = $doc->schema === 2;
        $seen = [];
        foreach (self::items($doc->metrics, $v2 ? 4096 : 64) as $metric) {
            self::fields($metric, 'name definition formula columns');
            self::identifier($metric->name);
            $v2 ? self::description($metric->definition) : self::prose($metric->definition);
            $v2 ? self::description($metric->formula) : self::prose($metric->formula);
            self::check(! isset($seen[$metric->name]));
            $seen[$metric->name] = true;
            $refs = [];
            foreach (self::items($metric->columns, 32, 1) as $ref) {
                self::check(isset($columns[$ref]) && ! isset($refs[$ref]));
                $refs[$ref] = true;
            }
        }
        $seen = [];
        foreach (self::items($doc->states, $v2 ? 32768 : 64) as $state) {
            self::fields($state, 'column code definition');
            self::check(isset($columns[$state->column]));
            if ($v2 && in_array($columns[$state->column]->type, ['string', 'enum', 'text'], true)) {
                self::description($state->code, 512);
            } else {
                self::stateCode($state->code, $columns[$state->column]->type);
            }
            $v2 ? self::description($state->definition) : self::prose($state->definition);
            self::check(! isset($seen[$state->column][$state->code]));
            $seen[$state->column][$state->code] = true;
        }
        $seen = [];
        foreach (self::items($doc->dates, $v2 ? 8192 : 64) as $date) {
            self::fields($date, 'column definition');
            $v2 ? self::description($date->definition) : self::prose($date->definition);
            self::check(in_array($columns[$date->column]->type ?? null, $v2 ? ['date', 'datetime', 'timestamp', 'time'] : ['date', 'datetime'], true) && ! isset($seen[$date->column]));
            $seen[$date->column] = true;
        }
        foreach (['include', 'exclude', 'limitations', 'unverified'] as $key) {
            $seen = [];
            foreach (self::items($doc->$key, 32) as $note) {
                $v2 ? self::description($note) : self::prose($note);
                self::check(! isset($seen[$note]));
                $seen[$note] = true;
            }
        }
    }

    private static function topics(stdClass $doc): void
    {
        $names = array_column($doc->tables, 'name');
        $known = [];
        foreach (self::items($doc->topics, 4096) as $topic) {
            self::fields($topic, 'name label entities synonyms body examples');
            self::identifier($topic->name);
            self::check(! isset($known[$topic->name]));
            $known[$topic->name] = true;
            self::description($topic->label, 512);
            self::description($topic->body, 16384);
            foreach (self::items($topic->entities, 1024) as $name) {
                self::check(in_array($name, $names, true));
            }
            foreach (self::items($topic->synonyms, 128) as $term) {
                self::description($term, 128);
            }
            foreach (self::items($topic->examples, 24) as $sql) {
                self::description($sql, 8192);
                AnalyticGuard::compile($sql, $doc->tables);
            }
        }
    }
}
