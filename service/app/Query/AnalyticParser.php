<?php

namespace App\Query;

use PhpMyAdmin\SqlParser\Context;
use PhpMyAdmin\SqlParser\Lexer;
use PhpMyAdmin\SqlParser\TokenType;
use RuntimeException;

/**
 * Positive, recursive SELECT grammar. Queries, sources, projections, column
 * paths, scalar subqueries and literals stay distinct until scope resolution.
 * String fragments in expression nodes are grammar terminals only.
 *
 * @internal
 */
final class AnalyticParser
{
    private const RESERVED = 'SELECT WITH RECURSIVE DISTINCT ALL FROM AS JOIN ON INNER LEFT RIGHT OUTER FULL CROSS NATURAL USING STRAIGHT_JOIN WHERE GROUP BY HAVING ORDER ASC DESC LIMIT OFFSET UNION EXCEPT INTERSECT INTO OUTFILE DUMPFILE PROCEDURE FOR LOCK IN SHARE MODE UPDATE DELETE INSERT ALTER DROP SET CALL EXECUTE GRANT CREATE TRUNCATE SHOW EXPLAIN USE VALUES WHEN THEN ELSE END CASE AND OR XOR NOT IS NULL LIKE BETWEEN EXISTS OVER PARTITION ROWS RANGE WINDOW FETCH RETURNING COLLATE ESCAPE';

    private const FUNCTIONS = [
        'COALESCE', 'IF', 'IFNULL', 'NULLIF', 'GREATEST', 'LEAST', 'ISNULL',
        'ABS', 'CEIL', 'CEILING', 'FLOOR', 'MOD', 'POW', 'POWER', 'SQRT', 'SIGN', 'ROUND', 'TRUNCATE',
        'LOG', 'LOG2', 'LOG10', 'EXP', 'LN', 'PI', 'SIN', 'COS', 'TAN', 'ASIN', 'ACOS', 'ATAN', 'RADIANS', 'DEGREES',
        'LOWER', 'UPPER', 'LCASE', 'UCASE', 'TRIM', 'LTRIM', 'RTRIM', 'CONCAT', 'CONCAT_WS', 'CHAR_LENGTH', 'LENGTH',
        'SUBSTR', 'SUBSTRING', 'SUBSTRING_INDEX', 'LEFT', 'RIGHT', 'REPLACE', 'REVERSE', 'LOCATE', 'INSTR', 'FIND_IN_SET',
        'FIELD', 'FORMAT', 'REGEXP_REPLACE', 'REGEXP_SUBSTR', 'REGEXP_INSTR', 'LPAD', 'RPAD',
        'DATE', 'TIME', 'DAY', 'DAYOFWEEK', 'DAYOFMONTH', 'DAYOFYEAR', 'DAYNAME', 'HOUR', 'MINUTE', 'SECOND', 'MICROSECOND',
        'MONTH', 'MONTHNAME', 'QUARTER', 'YEAR', 'WEEK', 'WEEKDAY', 'WEEKOFYEAR', 'YEARWEEK', 'LAST_DAY',
        'DATEDIFF', 'TIMEDIFF', 'DATE_ADD', 'DATE_SUB', 'ADDDATE', 'SUBDATE', 'ADDTIME', 'SUBTIME',
        'SEC_TO_TIME', 'TIME_TO_SEC', 'DATE_FORMAT', 'STR_TO_DATE', 'TIME_FORMAT', 'TIMESTAMP', 'FROM_DAYS', 'TO_DAYS',
        'FROM_UNIXTIME', 'UNIX_TIMESTAMP', 'CONVERT_TZ', 'NOW', 'CURDATE', 'CURTIME', 'CURRENT_DATE',
        'CURRENT_TIMESTAMP', 'CURRENT_TIME', 'UTC_DATE', 'UTC_TIME', 'UTC_TIMESTAMP',
        'JSON_EXTRACT', 'JSON_VALUE', 'JSON_QUERY', 'JSON_LENGTH', 'JSON_UNQUOTE', 'JSON_CONTAINS', 'JSON_CONTAINS_PATH',
        'JSON_TYPE', 'JSON_KEYS', 'JSON_VALID', 'JSON_ARRAY', 'JSON_OBJECT', 'JSON_SEARCH', 'JSON_DEPTH',
    ];

    private const AGGREGATES = [
        'COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'STD', 'STDDEV', 'STDDEV_POP', 'STDDEV_SAMP',
        'VARIANCE', 'VAR_POP', 'VAR_SAMP', 'BIT_AND', 'BIT_OR', 'BIT_XOR', 'GROUP_CONCAT', 'JSON_ARRAYAGG', 'JSON_OBJECTAGG',
    ];

    private const WINDOWS = [
        'ROW_NUMBER', 'RANK', 'DENSE_RANK', 'NTILE', 'PERCENT_RANK', 'CUME_DIST',
        'LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE', 'NTH_VALUE',
    ];

    private const PRECEDENCE = [
        'OR' => 1, 'XOR' => 2, 'AND' => 3,
        '=' => 5, '!=' => 5, '<>' => 5, '<' => 5, '>' => 5, '<=' => 5, '>=' => 5, '<=>' => 5,
        'IN' => 5, 'IS' => 5, 'LIKE' => 5, 'BETWEEN' => 5, 'REGEXP' => 5,
        '+' => 6, '-' => 6, '*' => 7, '/' => 7, '%' => 7, 'DIV' => 7, 'MOD' => 7,
    ];

    private array $tokens = [];

    private array $literals = [];

    private int $cursor = 0;

    private int $depth = 0;

    public function parse(#[\SensitiveParameter] string $sql): array
    {
        $this->require(strlen($sql) <= 65536 && mb_check_encoding($sql, 'UTF-8') && ! str_contains($sql, "\0"));
        // NO_BACKSLASH_ESCAPES: only '' escapes a quote. Extract text before
        // lexing because Lexer normalizes backslashes even in this mode.
        $indices = [];
        $masked = preg_replace_callback("/'(?:[^']++|'')*+'/", function ($m) use (&$indices) {
            // Identical expressions must compare equal before generating
            // individual bind positions (notably DATE_FORMAT in GROUP BY).
            $index = $indices[$m[0]] ??= count($indices);
            $this->literals[$index] = str_replace("''", "'", substr($m[0], 1, -1));

            return "'".$index."'";
        }, $sql);
        $this->require(is_string($masked) && ! preg_match('~--|/\*|\*/|[#;]~', $masked));
        $masked = preg_replace('/[ \t\r\n]+/', ' ', $masked);
        $this->require(Context::load('MariaDb110800'));
        Context::setMode(Context::SQL_MODE_NO_BACKSLASH_ESCAPES);
        $lexer = new Lexer($masked, true);
        $roundTrip = '';
        foreach ($lexer->list->tokens as $token) {
            $word = $token->token;
            $roundTrip .= $word;
            if ($word === '' || $token->type === TokenType::Whitespace) {
                continue;
            }
            $this->require(! in_array($token->type, [TokenType::Comment, TokenType::Delimiter, TokenType::Label], true));
            // MariaDB's lexer folds e.g. LEFT JOIN and absorbs signed numbers.
            if ($token->type === TokenType::Keyword) {
                array_push($this->tokens, ...explode(' ', $word));
            } elseif ($token->type === TokenType::Number && in_array($word[0], ['-', '+'], true)) {
                $this->tokens[] = $word[0];
                $this->tokens[] = substr($word, 1);
            } else {
                $this->tokens[] = $word;
            }
            $this->require(count($this->tokens) <= 4096);
        }
        $this->require(! $lexer->errors && $roundTrip === $masked);
        $query = $this->query();
        $this->require($this->cursor === count($this->tokens));

        return [$query, $this->literals];
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new RuntimeException;
        }
    }

    private function peek(int $ahead = 0): string
    {
        return strtoupper($this->tokens[$this->cursor + $ahead] ?? '');
    }

    private function accept(string $token): bool
    {
        if ($this->peek() !== $token) {
            return false;
        }
        $this->cursor++;

        return true;
    }

    private function expect(string $token): void
    {
        $this->require($this->accept($token));
    }

    private function choice(array $allowed): string
    {
        $key = $this->peek();
        $this->require(in_array($key, $allowed, true));
        $this->cursor++;

        return $key;
    }

    private function identifier(): string
    {
        $raw = $this->tokens[$this->cursor++] ?? '';
        $this->require(preg_match('/\A(\x60?)([A-Za-z_][A-Za-z_0-9]{0,63})\1\z/', $raw, $m) === 1);

        return $m[2];
    }

    private function alias(): ?string
    {
        if ($this->accept('AS')) {
            return $this->identifier();
        }
        if (preg_match('/\A[A-Z_\x60]/', $this->peek()) && ! in_array($this->peek(), explode(' ', self::RESERVED), true)) {
            return $this->identifier();
        }

        return null;
    }

    private function natural(): int
    {
        $word = $this->peek();
        $this->require(preg_match('/\A[0-9]{1,10}\z/', $word) === 1);
        $this->cursor++;

        return (int) $word;
    }

    private function query(): array
    {
        $this->require(++$this->depth <= 48);
        $ctes = [];
        if ($this->accept('WITH')) {
            $this->require($this->peek() !== 'RECURSIVE');
            do {
                $name = $this->identifier();
                $columns = [];
                if ($this->accept('(')) {
                    do {
                        $columns[] = $this->identifier();
                    } while ($this->accept(','));
                    $this->expect(')');
                }
                $this->expect('AS');
                $this->expect('(');
                $ctes[] = [$name, $columns, $this->query()];
                $this->expect(')');
            } while ($this->accept(','));
        }
        $branches = [['', $this->select()]];
        while ($this->accept('UNION')) {
            $union = $this->accept('ALL') ? ' UNION ALL ' : ' UNION ';
            if ($union === ' UNION ') {
                $this->accept('DISTINCT');
            }
            $branches[] = [$union, $this->select()];
        }
        $order = $this->order();
        $limit = null;
        $offset = 0;
        if ($this->accept('LIMIT')) {
            $limit = $this->natural();
            if ($this->accept(',')) {
                $offset = $limit;
                $limit = $this->natural();
            } elseif ($this->accept('OFFSET')) {
                $offset = $this->natural();
            }
        }
        $this->depth--;

        return compact('ctes', 'branches', 'order', 'limit', 'offset');
    }

    private function select(): array
    {
        $this->expect('SELECT');
        $distinct = $this->accept('DISTINCT');
        $items = [];
        do {
            $expr = $this->accept('*') ? ['star', []] : $this->expression();
            $alias = $this->alias();
            $this->require($expr[0] !== 'star' || $alias === null);
            $items[] = [$expr, $alias];
        } while ($this->accept(','));
        $sources = [];
        if ($this->accept('FROM')) {
            $sources[] = [' FROM ', $this->source(), null];
            while (in_array($this->peek(), ['JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS'], true)) {
                $kind = $this->peek() === 'JOIN' ? 'INNER' : $this->choice(['INNER', 'LEFT', 'RIGHT', 'CROSS']);
                if ($kind === 'LEFT' || $kind === 'RIGHT') {
                    $this->accept('OUTER');
                }
                $this->expect('JOIN');
                $source = $this->source();
                $on = null;
                if ($kind !== 'CROSS') {
                    $this->expect('ON');
                    $on = $this->expression();
                }
                $sources[] = [' '.$kind.' JOIN ', $source, $on];
            }
        }
        $where = $this->accept('WHERE') ? $this->expression() : null;
        $group = [];
        if ($this->accept('GROUP')) {
            $this->expect('BY');
            $group = $this->expressions();
        }
        $having = $this->accept('HAVING') ? $this->expression() : null;

        return compact('distinct', 'items', 'sources', 'where', 'group', 'having');
    }

    private function source(): array
    {
        if ($this->accept('(')) {
            $query = $this->query();
            $this->expect(')');
            $alias = $this->alias();
            $this->require($alias !== null);

            return [null, $alias, $query];
        }
        $path = [$this->identifier()];
        if ($this->accept('.')) {
            $path[] = $this->identifier();
        }

        return [$path, $this->alias(), null];
    }

    private function order(): array
    {
        $items = [];
        if ($this->accept('ORDER')) {
            $this->expect('BY');
            do {
                $expr = $this->expression();
                $direction = $this->accept('DESC') ? ' DESC' : '';
                if (! $direction && $this->accept('ASC')) {
                    $direction = ' ASC';
                }
                $items[] = [$expr, $direction];
            } while ($this->accept(','));
        }

        return $items;
    }

    private function expressions(): array
    {
        $items = [];
        do {
            $items[] = $this->expression();
        } while ($this->accept(','));

        return $items;
    }

    private function expression(int $min = 1): array
    {
        $this->require(++$this->depth <= 48);
        $left = $this->atom();
        $length = 0;
        while (true) {
            $negate = $this->peek() === 'NOT' && in_array($this->peek(1), ['IN', 'BETWEEN', 'LIKE', 'REGEXP'], true);
            $op = $this->peek($negate ? 1 : 0);
            $level = self::PRECEDENCE[$op] ?? 0;
            if ($level < $min) {
                break;
            }
            $this->require(++$length <= 128);
            $this->cursor += $negate ? 2 : 1;
            $parts = ['parts', '(', $left, ($negate ? ' NOT ' : ' ').$op.' '];
            if ($op === 'IS') {
                $parts[] = $this->accept('NOT') ? 'NOT ' : '';
                $parts[] = $this->choice(['NULL', 'TRUE', 'FALSE', 'UNKNOWN']);
            } elseif ($op === 'IN') {
                $this->expect('(');
                if ($this->isQuery()) {
                    $parts[] = ['subquery', $this->query(), true];
                } else {
                    $parts[] = ['parts', '(', ['list', $this->expressions()], ')'];
                }
                $this->expect(')');
            } elseif ($op === 'BETWEEN') {
                $parts[] = $this->expression($level + 1);
                $this->expect('AND');
                $parts[] = ' AND ';
                $parts[] = $this->expression($level + 1);
            } else {
                $parts[] = $this->expression($level + 1);
                if ($op === 'LIKE' && $this->accept('ESCAPE')) {
                    $parts[] = ' ESCAPE ';
                    $parts[] = $this->literal();
                }
            }
            $parts[] = ')';
            $left = $parts;
        }
        $this->depth--;

        return $left;
    }

    private function isQuery(): bool
    {
        return in_array($this->peek(), ['SELECT', 'WITH'], true);
    }

    private function literal(): array
    {
        $this->require(preg_match("/\A'([0-9]+)'\z/", $this->peek(), $m) === 1 && isset($this->literals[$m[1]]));
        $this->cursor++;

        return ['literal', (int) $m[1]];
    }

    private function atom(): array
    {
        $key = $this->peek();
        if ($this->accept('(')) {
            $expr = $this->isQuery() ? ['subquery', $this->query(), true] : $this->expression();
            $this->expect(')');

            return $expr;
        }
        if ($this->accept('EXISTS')) {
            $this->expect('(');
            $query = $this->query();
            $this->expect(')');

            return ['parts', 'EXISTS ', ['subquery', $query, false]];
        }
        if ($this->accept('NOT')) {
            return ['parts', '(NOT ', $this->expression(4), ')'];
        }
        if ($this->accept('-') || $this->accept('+')) {
            return ['parts', '('.$key.' ', $this->expression(8), ')'];
        }
        if ($this->accept('CASE')) {
            $parts = ['parts', 'CASE'];
            if ($this->peek() !== 'WHEN') {
                $parts[] = ' ';
                $parts[] = $this->expression();
            }
            do {
                $this->expect('WHEN');
                $parts[] = ' WHEN ';
                $parts[] = $this->expression();
                $this->expect('THEN');
                $parts[] = ' THEN ';
                $parts[] = $this->expression();
            } while ($this->peek() === 'WHEN');
            if ($this->accept('ELSE')) {
                $parts[] = ' ELSE ';
                $parts[] = $this->expression();
            }
            $this->expect('END');
            $parts[] = ' END';

            return $parts;
        }
        if ($this->accept('INTERVAL')) {
            return ['parts', 'INTERVAL ', $this->expression(8), ' '.$this->unit()];
        }
        if (str_starts_with($key, "'")) {
            return $this->literal();
        }
        if (preg_match('/\A[0-9]{1,65}(?:\.[0-9]{1,38})?\z/', $key) || in_array($key, ['NULL', 'TRUE', 'FALSE'], true)) {
            $this->cursor++;

            return ['parts', $key];
        }
        if ($this->peek(1) === '(') {
            $this->cursor += 2;

            return $this->functionCall($key);
        }
        if (in_array($key, ['CURRENT_DATE', 'CURRENT_TIMESTAMP', 'CURRENT_TIME'], true)) {
            $this->cursor++;

            return ['parts', $key];
        }
        $path = [$this->identifier()];
        while ($this->accept('.')) {
            $this->require(count($path) < 3);
            if ($this->accept('*')) {
                return ['star', $path];
            }
            $path[] = $this->identifier();
        }

        return ['column', $path];
    }

    private function unit(): string
    {
        return $this->choice(['YEAR', 'QUARTER', 'MONTH', 'WEEK', 'DAY', 'HOUR', 'MINUTE', 'SECOND', 'MICROSECOND', 'YEAR_MONTH', 'DAY_SECOND', 'HOUR_MINUTE']);
    }

    private function dataType(): string
    {
        $type = $this->choice(['SIGNED', 'UNSIGNED', 'CHAR', 'DECIMAL', 'DATE', 'DATETIME', 'TIME', 'DOUBLE', 'FLOAT']);
        if (in_array($type, ['SIGNED', 'UNSIGNED'], true)) {
            $this->accept('INTEGER');
        } elseif (in_array($type, ['CHAR', 'DECIMAL', 'DATETIME', 'TIME'], true) && $this->accept('(')) {
            $width = $this->natural();
            $this->require($width <= match ($type) {
                'CHAR' => 65535,
                'DECIMAL' => 65,
                default => 6,
            });
            $scale = '';
            if ($type === 'DECIMAL' && $this->accept(',')) {
                $n = $this->natural();
                $this->require($n <= min($width, 38));
                $scale = ', '.$n;
            }
            $this->expect(')');
            $type .= '('.$width.$scale.')';
        }

        return $type;
    }

    private function functionCall(string $name): array
    {
        if ($name === 'CAST' || $name === 'CONVERT') {
            $expr = $this->expression();
            $this->expect($name === 'CAST' ? 'AS' : ',');
            $type = $this->dataType();
            $this->expect(')');

            return ['parts', 'CAST(', $expr, ' AS '.$type.')'];
        }
        if ($name === 'EXTRACT') {
            $unit = $this->unit();
            $this->expect('FROM');
            $expr = $this->expression();
            $this->expect(')');

            return ['parts', 'EXTRACT('.$unit.' FROM ', $expr, ')'];
        }
        if ($name === 'TIMESTAMPDIFF' || $name === 'TIMESTAMPADD') {
            $unit = $this->unit();
            $this->expect(',');
            $first = $this->expression();
            $this->expect(',');
            $second = $this->expression();
            $this->expect(')');

            return ['parts', $name.'('.$unit.', ', $first, ', ', $second, ')'];
        }
        $aggregate = in_array($name, self::AGGREGATES, true);
        $window = in_array($name, self::WINDOWS, true);
        $this->require($aggregate || $window || in_array($name, self::FUNCTIONS, true));
        $distinct = $aggregate && $this->accept('DISTINCT');
        $parts = ['parts', $name.'('.($distinct ? 'DISTINCT ' : '')];
        if ($name === 'COUNT' && ! $distinct && $this->accept('*')) {
            $parts[] = '*';
        } elseif ($this->peek() !== ')') {
            $args = $this->expressions();
            if ($aggregate && ! in_array($name, ['GROUP_CONCAT', 'JSON_OBJECTAGG'], true) && ! ($name === 'COUNT' && $distinct)) {
                $this->require(count($args) === 1);
            }
            $parts[] = ['list', $args];
            if ($name === 'GROUP_CONCAT' || $name === 'JSON_ARRAYAGG') {
                $parts[] = ['order', $this->order()];
            }
        } else {
            $this->require(! $aggregate);
        }
        $this->expect(')');
        $parts[] = ')';
        if ($window || ($aggregate && $this->peek() === 'OVER')) {
            $this->require(! $distinct);
            $this->expect('OVER');
            $this->expect('(');
            $parts[] = ' OVER (';
            if ($this->accept('PARTITION')) {
                $this->expect('BY');
                $parts[] = 'PARTITION BY ';
                $parts[] = ['list', $this->expressions()];
            }
            $parts[] = ['order', $this->order()];
            if ($this->peek() === 'ROWS' || $this->peek() === 'RANGE') {
                $parts[] = ' '.$this->choice(['ROWS', 'RANGE']).' ';
                if ($this->accept('BETWEEN')) {
                    $parts[] = 'BETWEEN '.$this->boundary();
                    $this->expect('AND');
                    $parts[] = ' AND '.$this->boundary();
                } else {
                    $parts[] = $this->boundary();
                }
            }
            $this->expect(')');
            $parts[] = ')';
        }

        return $parts;
    }

    private function boundary(): string
    {
        if ($this->accept('CURRENT')) {
            $this->expect('ROW');

            return 'CURRENT ROW';
        }
        $n = $this->accept('UNBOUNDED') ? 'UNBOUNDED' : $this->natural();

        return $n.' '.$this->choice(['PRECEDING', 'FOLLOWING']);
    }
}
