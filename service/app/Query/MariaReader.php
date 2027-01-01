<?php

namespace App\Query;

use App\Context\BusinessContext;
use App\Pilot\Retail;
use App\Registry\Installation;
use App\Support\ControlDatabase;
use App\Support\OAuthMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

final class MariaReader implements ReadAdapter
{
    public function __construct(private BusinessContext $context, private MariaSession $session) {}

    public function query(Request $request, string $sourceId, string $version, #[\SensitiveParameter] string $sql, int $pageOffset = 0): array
    {
        $error = 'SOURCE_UNAVAILABLE';
        try {
            [$profile,$tables] = $this->authorize($request, $sourceId, $version);
            $plan = SelectGuard::compile($sql, $tables, $profile->analytics);
            [$text,$args] = $plan;
            [$suffix,$ordered] = QueryPage::limit($plan, $pageOffset, $profile->limits['rows']);

            return $this->session->run($profile, function (PDO $pdo) use ($profile, $tables, $text, $args, $suffix, $ordered, $request, $sourceId, $version) {
                $live = Structure::inspect($pdo, $profile);
                foreach ($tables as $i => $table) {
                    if ($live[$i]['kind'] !== $table->kind || $live[$i]['name'] !== $table->name || count($live[$i]['columns']) !== count($table->columns)) {
                        throw new RuntimeException('CONTEXT_STALE');
                    }
                    foreach ($table->columns as $j => $column) {
                        $field = $live[$i]['columns'][$j];
                        if ($column->name !== $field['name'] || ($column->physical_type ?? null) !== ($field['physical_type'] ?? null) || $column->type !== $field['type'] || $column->nullable !== $field['nullable']) {
                            throw new RuntimeException('CONTEXT_STALE');
                        }
                    }
                }
                if (app()->environment('staging') && ! Installation::enabled()) {
                    Retail::verify($pdo, $profile->schema);
                }
                $stmt = $pdo->prepare($text.$suffix);
                [$current] = $this->authorize($request, $sourceId, $version);
                if ($current->binding !== $profile->binding) {
                    throw new RuntimeException('CONTEXT_STALE');
                }
                $current->verifyCredential();
                $start = hrtime(true);
                try {
                    $stmt->execute($args);

                    return $this->result($stmt, $profile->limits, $start, $profile->analytics ? $ordered : null);
                } finally {
                    $stmt->closeCursor();
                }
            });
        } catch (AuthorizationException) {
            $error = 'FORBIDDEN';
        } catch (PDOException $e) {
            if (in_array($e->errorInfo[1] ?? 0, [1969, 2013], true)) {
                $error = 'TIMEOUT';
            } elseif (in_array($e->errorInfo[1] ?? 0, [1055, 1064, 1111, 1140, 1241, 1242, 1582], true)) {
                $error = 'SQL_DENIED';
            }
        } catch (Throwable $e) {
            if (in_array($e->getMessage(), ['SQL_DENIED', 'CONTEXT_STALE', 'RESULT_LIMIT', 'TIMEOUT', 'FORBIDDEN'], true)) {
                $error = $e->getMessage();
            }
        }
        throw new RuntimeException($error);
    }

    private function authorize(Request $request, string $id, string $version): array
    {
        if (! OAuthMode::enabled()) {
            throw new AuthorizationException;
        }

        return DB::connection(ControlDatabase::CONNECTION)->transaction(function () use ($request, $id, $version) {
            $context = $this->context->read($request, $id, version: $version);
            $profile = ReaderProfile::resolve($id);
            $columns = [];
            foreach ($context['tables'] as $table) {
                $columns[$table->name] = array_column($table->columns, 'name');
            }
            if ($profile->analytics !== (($context['schema'] ?? 1) === 2) || $profile->columns !== $columns) {
                throw new RuntimeException('CONTEXT_STALE');
            }

            return [$profile, $context['tables']];
        });
    }

    private function result(PDOStatement $stmt, array $limits, int $start, ?bool $ordered): array
    {
        $columns = [];
        for ($i = 0; $i < $stmt->columnCount(); $i++) {
            $meta = $stmt->getColumnMeta($i);
            $columns[] = ['name' => $meta['name'], 'type' => $meta['native_type']];
        }
        $result = ['columns' => $columns, 'rows' => [], 'row_count' => 0, 'truncated' => false, 'duration_ms' => 0, 'bytes' => 0];
        if ($ordered !== null) {
            $result['ordered'] = $ordered;
        }
        $size = 0;
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            if (hrtime(true) - $start > $limits['seconds'] * 1e9) {
                throw new RuntimeException('TIMEOUT');
            }
            $size += strlen(json_encode($row, JSON_THROW_ON_ERROR)) + 1;
            if ($size > $limits['bytes'] || count($result['rows']) >= $limits['rows']) {
                $result['truncated'] = true;
                break;
            }
            $result['rows'][] = $row;
        }
        $result['duration_ms'] = (int) ((hrtime(true) - $start) / 1000000);
        do {
            $result['row_count'] = count($result['rows']);
            do {
                $before = $result['bytes'];
                $result['bytes'] = strlen(json_encode($result, JSON_THROW_ON_ERROR));
            } while ($before !== $result['bytes']);
            if (hrtime(true) - $start > $limits['seconds'] * 1e9) {
                throw new RuntimeException('TIMEOUT');
            }
            if ($result['bytes'] <= $limits['bytes']) {
                return $result;
            }
            if (! $result['rows']) {
                throw new RuntimeException('RESULT_LIMIT');
            }
            array_pop($result['rows']);
            $result['truncated'] = true;
        } while (true);
    }
}
