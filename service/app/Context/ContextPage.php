<?php

namespace App\Context;

use Generator;
use RuntimeException;

/** One immutable catalog version, fetched in addressable slices. */
final class ContextPage
{
    public static function render(array $full, array $args): array
    {
        if (($full['schema'] ?? 1) !== 2) {
            if (isset($args['entity']) || isset($args['topic']) || isset($args['offset'])) {
                throw new RuntimeException('INVALID_INPUT');
            }

            return $full;
        }
        $entity = $args['entity'] ?? null;
        $topic = $args['topic'] ?? null;
        $offset = (int) ($args['offset'] ?? 0);
        $section = $args['section'] ?? 'all';
        if (($entity !== null && ! in_array($entity, array_column($full['tables'], 'name'), true))
            || ($topic !== null && ! in_array($topic, array_column($full['topics'], 'name'), true))
            || ($entity !== null && $topic !== null)
            || ($topic !== null && $section === 'structure')) {
            throw new RuntimeException('INVALID_INPUT');
        }
        $head = array_intersect_key($full, array_flip(['source_id', 'context_version', 'schema', 'dialect', 'language', 'currency', 'timezone', 'valid_from', 'expires_at', 'limits', 'missing_definitions']));
        $head['capabilities'] = [
            'single_select' => true, 'sql_max_bytes' => 65536, 'content_is_data' => true,
            'dialect_mode' => 'NO_BACKSLASH_ESCAPES,ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES',
            'session_timezone' => '+00:00', 'features' => ['qualified relations', 'joins', 'CTE', 'subqueries', 'union', 'windows', 'case', 'grouping', 'limit', 'offset'],
            'context' => 'Use an exact entity for columns, dates and states, or a topic for rules and examples. For more items repeat the same arguments with offset=next_offset and context_version.',
            'results' => 'Use a total ORDER BY including a unique tie-breaker. Repeat identical SQL with page_offset=next_offset. Pages are separate transactions. Keep one fixed cutoff. Never treat partial results as totals.',
        ];
        $rows = [];
        $bytes = 0;
        $seen = 0;
        $more = false;
        foreach (self::items($full, $section, $entity, $topic) as $item) {
            if ($seen++ < $offset) {
                continue;
            }
            $size = strlen(json_encode($item, JSON_THROW_ON_ERROR)) + 1;
            if ($bytes + $size > ($rows ? 65536 : Metadata::MAX_BYTES - 4096) || count($rows) >= 128) {
                if (! $rows) {
                    throw new RuntimeException('RESULT_LIMIT');
                }
                $more = true;
                break;
            }
            $rows[] = $item;
            $bytes += $size;
        }
        if ($offset > 0 && ! $rows) {
            throw new RuntimeException('INVALID_INPUT');
        }

        return $head + ['items' => $rows, 'offset' => $offset, 'item_count' => count($rows), 'truncated' => $more,
            'next_offset' => $more ? $offset + count($rows) : null];
    }

    private static function items(array $doc, string $section, ?string $entity, ?string $topic): Generator
    {
        if ($topic !== null) {
            foreach ($doc['topics'] as $item) {
                if ($item->name === $topic) {
                    yield ['kind' => 'topic', 'name' => $topic, 'body' => $item->body, 'label' => $item->label];
                    foreach (['entities', 'synonyms', 'examples'] as $key) {
                        foreach ($item->$key as $value) {
                            yield ['kind' => $key, 'topic' => $topic, 'value' => $value];
                        }
                    }

                    return;
                }
            }
        }
        $belongs = static fn (string $ref): bool => substr($ref, 0, strrpos($ref, '.')) === $entity;
        if ($section !== 'semantics') {
            foreach ($doc['tables'] as $table) {
                if ($entity === null) {
                    yield ['kind' => $table->kind, 'name' => $table->name, 'label' => $table->label, 'column_count' => count($table->columns)];
                } elseif ($entity === $table->name) {
                    yield ['kind' => $table->kind, 'name' => $entity, 'definition' => $table->definition, 'key' => $table->key, 'label' => $table->label];
                    foreach ($table->columns as $column) {
                        yield ['kind' => 'column', 'entity' => $entity, 'value' => $column];
                    }
                }
            }
            foreach ($doc['relationships'] as $relation) {
                if ($entity === null || $belongs($relation->from[0]) || $belongs($relation->to[0])) {
                    yield ['kind' => 'relationship', 'value' => $relation];
                }
            }
        }
        if ($section !== 'structure') {
            foreach ($doc['topics'] as $item) {
                if ($entity === null || in_array($entity, $item->entities, true)) {
                    yield ['kind' => 'topic', 'name' => $item->name, 'label' => $item->label, 'synonyms' => $item->synonyms];
                }
            }
            foreach (['include', 'exclude', 'limitations', 'unverified'] as $field) {
                foreach ($doc[$field] as $note) {
                    yield ['kind' => $field, 'value' => $note];
                }
            }
            foreach (['metrics', 'states', 'dates'] as $field) {
                foreach ($doc[$field] as $item) {
                    if ($entity === null && $field !== 'metrics') {
                        continue;
                    }
                    $refs = $item->columns ?? [$item->column];
                    if ($entity === null || array_filter($refs, $belongs)) {
                        yield ['kind' => $field, 'value' => $item];
                    }
                }
            }
        }
    }
}
