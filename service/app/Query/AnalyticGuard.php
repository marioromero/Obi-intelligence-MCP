<?php

namespace App\Query;

use App\Context\Metadata;
use RuntimeException;
use Throwable;

/**
 * Rebuild one read-only query from the analytic grammar and the authorized
 * catalog. No input SQL fragment is spliced into the statement. Every
 * reference, even a correlated one, binds to an explicit internal relation.
 */
final class AnalyticGuard
{
    private array $catalog = [];

    private array $byName = [];

    private int $serial = 0;

    private int $reads = 0;

    private int $expansion = 0;

    /** @return array{string, list<string>, ?int, int, bool} */
    public static function compile(#[\SensitiveParameter] string $sql, array $tables): array
    {
        try {
            [$tree, $values] = (new AnalyticParser)->parse($sql);
            $guard = new self;
            $guard->catalog($tables);
            [$safe] = $guard->query($tree, [], [], true);
            $guard->check($guard->reads > 0 && strlen($safe) <= 524288);
            // Binding order follows the final SQL, not the order in which
            // we resolved FROM, projections, nested queries and aliases.
            $args = [];
            $bytes = 0;
            $text = preg_replace_callback('/\?([0-9]+)\?/', function ($match) use (&$args, &$bytes, $values, $guard) {
                $value = $values[$match[1]];
                $bytes += strlen($value);
                $guard->check($bytes <= 1048576 && count($args) < 8192);
                $args[] = $value;

                return '?';
            }, $safe);
            $guard->check(is_string($text) && substr_count($text, '?') === count($args));

            return [$text, $args, $tree['limit'], $tree['offset'], $tree['order'] !== []];
        } catch (Throwable) {
            throw new RuntimeException('SQL_DENIED');
        }
    }

    private function check(bool $ok): void
    {
        if (! $ok) {
            throw new RuntimeException;
        }
    }

    private function quote(string $name): string
    {
        $this->check(preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $name) === 1);

        return chr(96).$name.chr(96);
    }

    private function columnMap(array $names): array
    {
        $this->check(count($names) > 0 && count($names) <= 4096);
        $columns = [];
        foreach ($names as $name) {
            $this->quote($name);
            $key = strtolower($name);
            $this->check(! isset($columns[$key]));
            $columns[$key] = $name;
        }

        return $columns;
    }

    private function catalog(array $tables): void
    {
        foreach ($tables as $table) {
            $name = $table->name;
            $path = explode('.', $name);
            $this->check(count($path) <= 2 && ! isset($this->catalog[$name]));
            foreach ($path as $part) {
                $this->check(Metadata::safeName($part));
            }
            if (count($path) === 2) {
                $this->check(! in_array(strtolower($path[0]), ['information_schema', 'mysql', 'performance_schema', 'sys'], true));
            }
            $relation = implode('.', array_map($this->quote(...), $path));
            $columns = $this->columnMap(array_column($table->columns, 'name'));
            $this->check(count($columns) === count($table->columns));
            foreach ($columns as $column) {
                $this->check(Metadata::safeName($column));
            }
            $this->catalog[$name] = [$relation, $columns];
            $this->byName[end($path)][] = $name;
        }
    }

    private function internal(string $kind): string
    {
        do {
            $name = '_obi_'.$kind.(++$this->serial);
        } while (isset($this->byName[$name]));

        return $this->quote($name);
    }

    /** Returns reconstructed SQL and the projected column map. */
    private function query(array $node, array $ctes, array $parents, bool $outer = false): array
    {
        $definitions = [];
        foreach ($node['ctes'] as [$name]) {
            $key = strtolower($name);
            $this->check(! array_key_exists($key, $ctes));
            // Never resolve a self/forward reference to a physical table.
            $ctes[$key] = null;
        }
        foreach ($node['ctes'] as [$name, $names, $body]) {
            [$statement, $columns] = $this->query($body, $ctes, []);
            $internal = $this->internal('cte');
            $signature = $internal;
            if ($names !== []) {
                $this->check(count($names) === count($columns));
                $columns = $this->columnMap($names);
                $signature .= ' ('.implode(', ', array_map($this->quote(...), $names)).')';
            }
            $definitions[] = $signature.' AS ('.$statement.')';
            $ctes[strtolower($name)] = [$internal, $columns];
        }

        $sql = $definitions ? 'WITH '.implode(', ', $definitions).' ' : '';
        $outputs = null;
        foreach ($node['branches'] as [$union, $branch]) {
            [$text, $fields, $scope, $aliases] = $this->select($branch, $ctes, $parents);
            $outputs ??= $fields;
            $this->check(count($outputs) === count($fields));
            $sql .= $union.$text;
        }
        if (count($node['branches']) > 1) {
            // Global ORDER BY in UNION sees only the first projection.
            $scope = [];
            $aliases = array_map($this->quote(...), $outputs);
        }
        $sql .= $this->order($node['order'], $scope, $ctes, $aliases);
        if (! $outer && $node['limit'] !== null) {
            $sql .= ' LIMIT '.$node['limit'].' OFFSET '.$node['offset'];
        }
        $this->check(strlen($sql) <= 524288);

        return [$sql, $outputs];
    }

    private function source(array $node, array $ctes): array
    {
        [$path, $alias, $body] = $node;
        if ($body !== null) {
            // A derived table is not a LATERAL relation.
            [$statement, $columns] = $this->query($body, $ctes, []);
            $relation = '('.$statement.')';
            $keys = [$alias];
        } else {
            $name = implode('.', $path);
            if (count($path) === 1 && array_key_exists(strtolower($name), $ctes)) {
                $this->check(isset($ctes[strtolower($name)]));
                [$relation, $columns] = $ctes[strtolower($name)];
            } else {
                if (count($path) === 1 && ! isset($this->catalog[$name])) {
                    $matches = $this->byName[$name] ?? [];
                    $this->check(count($matches) === 1);
                    $name = $matches[0];
                }
                $this->check(isset($this->catalog[$name]));
                [$relation, $columns] = $this->catalog[$name];
                $this->reads++;
            }
            $keys = $alias !== null ? [$alias] : array_unique([$name, end($path)]);
        }
        $internal = $this->internal('r');
        $keys = array_map('strtolower', $keys);

        return [$relation.' AS '.$internal, compact('keys', 'internal', 'columns')];
    }

    private function select(array $node, array $ctes, array $parents): array
    {
        $scope = [[], ...$parents];
        $from = '';
        $used = [];
        foreach ($node['sources'] as [$join, $source, $on]) {
            [$text, $binding] = $this->source($source, $ctes);
            $key = $binding['keys'][0];
            $this->check(! isset($used[$key]));
            $used[$key] = true;
            $scope[0][] = $binding;
            $from .= $join.$text;
            if ($on !== null) {
                $from .= ' ON '.$this->render($on, $scope, $ctes);
            }
        }

        $projection = [];
        $aliases = [];
        $outputs = [];
        foreach ($node['items'] as [$expr, $alias]) {
            if ($expr[0] === 'star') {
                $bindings = $expr[1] ? [$this->resolve($scope, $expr[1])] : $scope[0];
                $this->check($bindings !== []);
                foreach ($bindings as $binding) {
                    foreach ($binding['columns'] as $column) {
                        $text = $binding['internal'].'.'.$this->quote($column);
                        $this->project($projection, $aliases, $outputs, $column, $text);
                    }
                }
            } else {
                $text = $this->render($expr, $scope, $ctes);
                $alias ??= $expr[0] === 'column' ? end($expr[1]) : 'expr_'.(count($outputs) + 1);
                $this->project($projection, $aliases, $outputs, $alias, $text);
            }
        }
        $sql = ($node['distinct'] ? 'SELECT DISTINCT ' : 'SELECT ').implode(', ', $projection).$from;
        if ($node['where'] !== null) {
            $sql .= ' WHERE '.$this->render($node['where'], $scope, $ctes);
        }
        if ($node['group']) {
            $group = [];
            foreach ($node['group'] as $expr) {
                $group[] = $this->sortTerm($expr, $scope, $ctes, $aliases);
            }
            $sql .= ' GROUP BY '.implode(', ', $group);
        }
        if ($node['having'] !== null) {
            $sql .= ' HAVING '.$this->render($node['having'], $scope, $ctes, $aliases);
        }

        return [$sql, $outputs, $scope, $aliases];
    }

    private function project(array &$projection, array &$aliases, array &$outputs, string $name, string $text): void
    {
        $key = strtolower($name);
        $this->check(! isset($outputs[$key]) && count($outputs) < 4096);
        $this->charge($text);
        $outputs[$key] = $name;
        $aliases[$key] = $text;
        $projection[] = $text.' AS '.$this->quote($name);
    }

    /** An inner alias shadows the same outer alias even when the field is forbidden. */
    private function resolve(array $scope, array $path, ?string $column = null): array
    {
        $qualifier = strtolower(implode('.', $path));
        foreach ($scope as $bindings) {
            $matches = [];
            foreach ($bindings as $binding) {
                if ($qualifier !== ''
                    ? in_array($qualifier, $binding['keys'], true)
                    : isset($binding['columns'][$column])) {
                    $matches[] = $binding;
                }
            }
            if ($matches) {
                $this->check(count($matches) === 1 && ($column === null || isset($matches[0]['columns'][$column])));

                return $matches[0];
            }
        }
        throw new RuntimeException;
    }

    private function charge(string $sql): void
    {
        $this->expansion += strlen($sql);
        $this->check($this->expansion <= 1048576);
    }

    private function render(array $expr, array $scope, array $ctes, array $aliases = []): string
    {
        switch ($expr[0]) {
            case 'literal':
                return '?'.$expr[1].'?';
            case 'column':
                $path = $expr[1];
                $key = strtolower(array_pop($path));
                if (! $path && isset($aliases[$key])) {
                    // Expand a checked expression rather than allowing MariaDB
                    // to resolve an alias as an unlisted physical column.
                    $this->charge($aliases[$key]);

                    return $aliases[$key];
                }
                $binding = $this->resolve($scope, $path, $key);

                return $binding['internal'].'.'.$this->quote($binding['columns'][$key]);
            case 'subquery':
                [$sql, $columns] = $this->query($expr[1], $ctes, $scope);
                $this->check(! $expr[2] || count($columns) === 1);

                return '('.$sql.')';
            case 'parts':
                $sql = '';
                foreach (array_slice($expr, 1) as $part) {
                    $sql .= is_string($part) ? $part : $this->render($part, $scope, $ctes, $aliases);
                }

                return $sql;
            case 'list':
                return implode(', ', array_map(fn ($item) => $this->render($item, $scope, $ctes, $aliases), $expr[1]));
            case 'order':
                return $this->order($expr[1], $scope, $ctes, $aliases);
            default:
                throw new RuntimeException;
        }
    }

    private function sortTerm(array $expr, array $scope, array $ctes, array $aliases): string
    {
        $sql = $this->render($expr, $scope, $ctes, $aliases);
        // Separate PDO placeholders need not compare as the same expression
        // under ONLY_FULL_GROUP_BY. Reuse matching projections by ordinal.
        // Explicit numeric ordinals must remain exactly as requested.
        if ($aliases && ($expr[0] === 'column' || str_contains($sql, '?'))) {
            $index = array_search($sql, array_values($aliases), true);
            if ($index !== false) {
                return (string) ($index + 1);
            }
        }

        return $sql;
    }

    private function order(array $items, array $scope, array $ctes, array $aliases): string
    {
        $order = [];
        foreach ($items as [$expr, $direction]) {
            $order[] = $this->sortTerm($expr, $scope, $ctes, $aliases).$direction;
        }

        return $order ? ' ORDER BY '.implode(', ', $order) : '';
    }
}
