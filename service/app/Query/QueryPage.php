<?php

namespace App\Query;

use RuntimeException;

/** SQL LIMIT describes the requested result. Page size only bounds transport. */
final class QueryPage
{
    public static function limit(array $plan, int $pageOffset, int $pageSize): array
    {
        $limit = $plan[2] ?? null;
        $base = $plan[3] ?? 0;
        $ordered = $plan[4] ?? false;
        if ($pageOffset < 0 || (($base > 0 || $pageOffset > 0) && ! $ordered)
            || ($limit !== null && $pageOffset > $limit)
            || $pageOffset > PHP_INT_MAX - $base) {
            throw new RuntimeException('SQL_DENIED');
        }
        $fetch = $limit === null ? $pageSize + 1 : min($pageSize + 1, $limit - $pageOffset);
        $start = $base + $pageOffset;

        return [' LIMIT '.$fetch.($start ? ' OFFSET '.$start : ''), $ordered];
    }
}
