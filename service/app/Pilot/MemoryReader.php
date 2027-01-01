<?php

namespace App\Pilot;

use App\Context\BusinessContext;
use App\Context\PrivateImport;
use App\Query\ReadAdapter;
use App\Query\SelectGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use RuntimeException;
use SQLite3;
use Throwable;

/** A single approved shop per request. This handle never opens the control database. */
final class MemoryReader implements ReadAdapter
{
    public function __construct(private BusinessContext $context) {}

    public function query(Request $request, string $sourceId, string $version, #[\SensitiveParameter] string $sql, int $pageOffset = 0): array
    {
        $shop = array_search($sourceId, Retail::SHOPS, true);
        if ($pageOffset !== 0 || ! $shop || ! PilotMode::memory()) {
            throw new RuntimeException('FORBIDDEN');
        }
        $context = $this->context->read($request, $sourceId, version: $version);
        if ($context['dialect'] !== 'sqlite') {
            throw new RuntimeException('CONTEXT_STALE');
        }
        [$text,$args] = SelectGuard::compile($sql, $context['tables']);
        self::checkSubset($text);
        $lock = fopen(PrivateImport::directory(), 'r');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('SOURCE_UNAVAILABLE');
        }
        try {
            $start = hrtime(true);
            $db = self::fixture($shop);
            $stmt = $db->prepare($text.' LIMIT '.(Retail::POLICY['rows'] + 1));
            if (! $stmt->readOnly()) {
                throw new RuntimeException('SQL_DENIED');
            }
            foreach ($args as $index => $arg) {
                $stmt->bindValue($index + 1, $arg, SQLITE3_TEXT);
            }
            $this->context->assertCurrent($request, $sourceId, $version);
            $result = $stmt->execute();
            $columns = $rows = [];
            for ($i = 0; $i < $result->numColumns(); $i++) {
                $columns[] = ['name' => $result->columnName($i), 'type' => 'NULL'];
            }
            $truncated = false;
            while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                if (count($rows) === Retail::POLICY['rows']) {
                    $truncated = true;
                    break;
                }
                foreach ($row as $i => $value) {
                    if ($value !== null) {
                        $columns[$i]['type'] = is_int($value) ? 'INTEGER' : 'TEXT';
                        $row[$i] = (string) $value;
                    }
                }
                $rows[] = $row;
            }
            $elapsed = (int) ((hrtime(true) - $start) / 1e6);
            if ($elapsed >= 1000 * Retail::POLICY['seconds']) {
                throw new RuntimeException('TIMEOUT');
            }

            return compact('columns', 'rows', 'truncated') + ['duration_ms' => $elapsed];
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException(in_array($e->getMessage(), ['TIMEOUT', 'CONTEXT_STALE', 'SQL_DENIED'], true) ? $e->getMessage() : 'SOURCE_UNAVAILABLE');
        } finally {
            if (isset($db)) {
                $db->close();
            }
            fclose($lock);
        }
    }

    // Check only the canonical compiler output. A single join bounds work to 24 x 24 pairs.
    private static function checkSubset(string $text): void
    {
        $plain = str_replace(chr(96), '', $text);
        if (substr_count($plain, ' JOIN ') > 1 || str_contains($plain, ' HAVING ')
            || preg_match('~\b(?:YEAR|MONTH|DAY|DATE|AVG|MIN|MAX|ABS|ROUND)\(| [*/+-] ~i', $plain)) {
            throw new RuntimeException('SQL_DENIED');
        }
        // SQLite normally accepts ambiguous non-grouped columns in aggregate queries.
        $groups = [];
        if (preg_match('/ GROUP BY (.+?)(?: ORDER BY |$)/', $plain, $match)) {
            $groups = explode(', ', $match[1]);
        }
        if ($groups || preg_match('/\b(?:SUM|COUNT)\(/i', $plain)) {
            $fields = explode(', ', explode(' FROM ', substr($plain, 7), 2)[0]);
            if (str_contains($plain, ' ORDER BY ')) {
                foreach (explode(', ', explode(' ORDER BY ', $plain, 2)[1]) as $order) {
                    $fields[] = preg_replace('/ (ASC|DESC)$/', '', $order);
                }
            }
            foreach ($fields as $field) {
                $expr = explode(' AS ', $field, 2)[0];
                if (! in_array($expr, $groups, true) && ! preg_match('/^(COUNT\(.+\)|SUM\(\w+\.net_clp\))$/D', $expr)) {
                    throw new RuntimeException('SQL_DENIED');
                }
            }
        }
    }

    private static function fixture(string $shop): SQLite3
    {
        $db = new SQLite3(':memory:');
        $db->enableExceptions(true);
        $db->exec('PRAGMA temp_store=MEMORY');
        $db->exec('CREATE TABLE receipts(id INTEGER PRIMARY KEY,period_code TEXT,state TEXT,paid_on TEXT)');
        $db->exec('CREATE TABLE items(id INTEGER PRIMARY KEY,receipt_id INTEGER,category TEXT,net_clp INTEGER)');
        foreach (Retail::rows($shop) as $table => $rows) {
            $insert = $db->prepare("INSERT INTO $table VALUES (?,?,?,?)");
            foreach ($rows as $row) {
                foreach ($row as $i => $value) {
                    $insert->bindValue($i + 1, $value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT);
                }
                $insert->execute()->finalize();
                $insert->reset();
            }
            $insert->close();
        }
        $db->exec('PRAGMA query_only=ON');
        if ($db->querySingle('PRAGMA query_only') !== 1 || ! $db->setAuthorizer(
            static function (int $action, ?string $a, ?string $b, ?string $database): int {
                $ok = match ($action) {
                    SQLite3::SELECT => true,
                    SQLite3::READ => $database === 'main' && isset(Retail::COLUMNS[$a]) && ($b === '' || in_array($b, Retail::COLUMNS[$a], true)),
                    SQLite3::FUNCTION => in_array(strtolower((string) $b), ['sum', 'count'], true),
                    default => false,
                };

                return $ok ? SQLite3::OK : SQLite3::DENY;
            }
        )) {
            throw new RuntimeException;
        }

        return $db;
    }
}
