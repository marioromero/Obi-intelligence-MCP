<?php

namespace App\Query;

use PhpMyAdmin\SqlParser\Context;
use PhpMyAdmin\SqlParser\Lexer;
use PhpMyAdmin\SqlParser\Parser;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;
use PhpMyAdmin\SqlParser\TokenType;
use RuntimeException;
use Throwable;

final class SelectGuard
{
    private const ID = '[A-Za-z_][A-Za-z0-9_]{0,63}';

    private array $aliases = [];

    private array $parameters = [];

    public static function compile(#[\SensitiveParameter] string $sql, array $tables, bool $analytics = false): array
    {
        if ($analytics) {
            return AnalyticGuard::compile($sql, $tables);
        }
        try {
            return (new self)->build($sql, $tables);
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

    private function tokens(Lexer $lexer): array
    {
        $this->check(! $lexer->errors && count($lexer->list->tokens) <= 512);
        $out = [];
        foreach ($lexer->list->tokens as $token) {
            if ($token->type === TokenType::Whitespace || $token->token === '') {
                continue;
            }
            $this->check($token->type !== TokenType::Comment);
            $out[] = $token->type === TokenType::Keyword ? strtoupper($token->token) : $token->token;
        }

        return $out;
    }

    private function build(string $sql, array $tables): array
    {
        $this->check(strlen($sql) <= 65536 && preg_match("/\A[A-Za-z0-9_.,' ()*+\/=<>!\t\r\n-]+\z/", $sql)
            && ! preg_match('~--|/\*|\*/|\b(?:union|with|into|procedure|lock|for|outfile|dumpfile|intersect|except)\b~i', $sql)
            && preg_match('/\A\s*SELECT\s/i', $sql) && preg_match_all('/\bselect\b/i', $sql) === 1
            && substr_count($sql, '(') <= 24);
        $this->check(Context::load('MariaDb110800'));
        Context::setMode(Context::SQL_MODE_NO_BACKSLASH_ESCAPES);
        $lexer = new Lexer($sql);
        $tokens = $this->tokens($lexer);
        $parser = new Parser($lexer->list);
        $this->check(! $parser->errors && count($parser->statements) === 1);
        $ast = $parser->statements[0];
        $this->check($ast instanceof SelectStatement && count($ast->from) === 1 && ! $ast->union
            && ! $ast->into && ! $ast->endOptions && ! $ast->procedure && ! $ast->limit && ! $ast->options->options
            && count($ast->expr) <= 24 && count($ast->join ?? []) <= 3);
        $allowed = [];
        foreach ($tables as $table) {
            $allowed[$table->name] = array_column($table->columns, 'name');
        }
        $from = $this->relation($ast->from[0], $allowed);
        foreach ($ast->join ?? [] as $join) {
            $this->check(in_array($join->type, ['JOIN', 'INNER', 'LEFT'], true) && ! $join->using && count($join->on) === 1);
            $from .= ' '.($join->type === 'JOIN' ? '' : $join->type.' ').'JOIN '.$this->relation($join->expr, $allowed);
            $on = $join->on[0];
            $this->check($on->operator === '=');
            $left = $this->column($on->leftOperand);
            $right = $this->column($on->rightOperand);
            $alias = $join->expr->alias ?? $join->expr->table;
            $this->check(str_starts_with($left, '@'.$alias.'@.') !== str_starts_with($right, '@'.$alias.'@.'));
            $from .= ' ON '.$left.' = '.$right;
        }
        $projection = $names = [];
        foreach ($ast->expr as $item) {
            $expr = $this->expression($item->expr);
            if ($item->alias !== null) {
                $name = $item->alias;
                $expr .= ' AS '.$this->quote($name);
            } else {
                $this->check($expr === $this->column($item->expr));
                $name = $item->column;
            }
            $this->check(is_string($name) && ! isset($names[strtolower($name)]));
            $names[strtolower($name)] = true;
            $projection[] = $expr;
        }
        $this->check(count($projection) > 0);
        $safe = 'SELECT '.implode(', ', $projection).' FROM '.$from;
        if ($ast->where) {
            $safe .= ' WHERE '.$this->conditions($ast->where, false);
        }
        if ($ast->group) {
            $safe .= ' GROUP BY '.implode(', ', array_map(fn ($node) => $this->column($node->expr->expr), $ast->group));
        }
        if ($ast->having) {
            $safe .= ' HAVING '.$this->conditions($ast->having, true);
        }
        if ($ast->order) {
            $order = [];
            foreach ($ast->order as $node) {
                $this->check(in_array($node->type->value, ['ASC', 'DESC'], true));
                $order[] = $this->expression($node->expr->expr).' '.$node->type->value;
            }
            $safe .= ' ORDER BY '.implode(', ', $order);
        }
        // Round trip every token, including parts a tolerant parser might discard.
        $plain = str_replace('@', '', $safe);
        $this->check($tokens === $this->tokens(new Lexer($plain)));
        $compiled = preg_replace_callback("/'([^']*)'/", function ($match) {
            $this->parameters[] = $match[1];

            return '?';
        }, str_replace('@', chr(96), $safe));

        return [$compiled, $this->parameters];
    }

    private function quote(string $name): string
    {
        $this->check(preg_match('/\A'.self::ID.'\z/', $name) === 1);

        return '@'.$name.'@';
    }

    private function relation(object $node, array $allowed): string
    {
        $name = $node->table;
        $alias = $node->alias ?? $name;
        $this->check(! $node->database && isset($allowed[$name]) && ! in_array(strtolower($alias), array_map('strtolower', array_keys($this->aliases)), true));
        $this->aliases[$alias] = $allowed[$name];

        return $this->quote($name).($node->alias === null ? '' : ' AS '.$this->quote($alias));
    }

    private function column(string $text): string
    {
        $parts = explode('.', trim($text));
        $this->check(count($parts) === 2 && in_array($parts[1], $this->aliases[$parts[0]] ?? [], true));

        return $this->quote($parts[0]).'.'.$this->quote($parts[1]);
    }

    private function expression(string $text): string
    {
        if (preg_match('/\A(COUNT|SUM|AVG|MIN|MAX|ABS|ROUND|YEAR|MONTH|DAY|DATE)\(([^()]+)\)\z/i', $text, $m)) {
            $fn = strtoupper($m[1]);
            if ($fn === 'COUNT' && trim($m[2]) === '*') {
                return 'COUNT(*)';
            }

            return $fn.'('.$this->column($m[2]).')';
        }
        if (preg_match('~\A([^+*/-]+)([+*/-])\s*([0-9]{1,10}(?:\.[0-9]{1,6})?)\z~', $text, $m)) {
            return $this->column($m[1]).' '.$m[2].' '.$m[3];
        }

        return $this->column($text);
    }

    private function conditions(array $nodes, bool $having): string
    {
        $this->check(count($nodes) % 2 === 1 && count($nodes) <= 15);
        $terms = [];
        foreach ($nodes as $i => $node) {
            if ($i % 2) {
                $this->check($node->isOperator && strtoupper($node->expr) === 'AND');

                continue;
            }
            $left = $having ? $this->expression($node->leftOperand) : $this->column($node->leftOperand);
            $this->check(in_array($node->operator, ['=', '<>', '!=', '<', '>', '<=', '>='], true)
                && preg_match("/\A(?:[0-9]{1,20}(?:\.[0-9]{1,10})?|'[a-zA-Z0-9 _.:\/-]{0,128}')\z/", $node->rightOperand));
            $terms[] = $left.' '.$node->operator.' '.$node->rightOperand;
        }

        return implode(' AND ', $terms);
    }
}
