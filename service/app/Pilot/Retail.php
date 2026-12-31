<?php

namespace App\Pilot;

use PDO;
use RuntimeException;

final class Retail
{
    public const SHOPS = [
        'bruma' => 'da054826-515c-43c0-a0d7-30f0df9e61cf',
        'junco' => '66ce9a79-2880-4665-aa29-2f7a29ed2462',
    ];

    public const COLUMNS = [
        'receipts' => ['id', 'period_code', 'state', 'paid_on'],
        'items' => ['id', 'receipt_id', 'category', 'net_clp'],
    ];

    public const POLICY = ['version' => 1, 'allowlist' => ['receipts', 'items'], 'rows' => 6, 'seconds' => 2, 'bytes' => 8192];

    public static function document(): string
    {
        return file_get_contents(__DIR__.'/../../resources/pilot/retail.json');
    }

    public static function memoryDocument(): string
    {
        $doc = json_decode(self::document(), true, 16, JSON_THROW_ON_ERROR);
        $doc['dialect'] = 'sqlite';
        $doc['tables'][1]['columns'][3]['type'] = 'integer';
        $doc['limitations'][] = 'SQLite en memoria. Solo un JOIN, SUM y COUNT con columnas calificadas. No usar funciones de fecha, cálculos ni HAVING. Usar period_code para agrupar por mes.';

        return json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function rows(string $shop): array
    {
        $months = match ($shop) {
            'bruma' => [[100001, 20002, 30003, 40004], [130001, 50002, 20003, 60004], [150001, 70002, 80003, 90004]],
            'junco' => [[20000, 10000, 30000, 15000], [21000, 12000, 17000, 10000], [32000, 15000, 18000, 25000]],
        };
        $receipts = $items = [];
        foreach ($months as $i => $amounts) {
            $month = sprintf('2026-%02d', $i + 1);
            foreach (['emitido', 'emitido', 'anulado', 'borrador'] as $j => $state) {
                $id = count($receipts) + 1;
                $receipts[] = [(string) $id, $month, $state, $j === 0 ? $month.'-15' : null];
                foreach (['libros', 'papeleria'] as $k => $category) {
                    $items[] = [(string) (count($items) + 1), (string) $id, $category, (string) ($amounts[2 * $j + $k] ?? 999999)];
                }
            }
        }

        return compact('receipts', 'items');
    }

    /** Compare the complete fixture in the same read-only InnoDB snapshot used by the client. */
    public static function verify(PDO $pdo, string $schema): void
    {
        if ((int) $pdo->query('SELECT @@skip_networking')->fetchColumn() !== 1) {
            throw new RuntimeException;
        }
        foreach (self::rows(substr($schema, 8)) as $table => $expected) {
            $columns = implode(',', self::COLUMNS[$table]);
            $actual = $pdo->query("SELECT $columns FROM $table ORDER BY id LIMIT 25")->fetchAll(PDO::FETCH_NUM);
            if ($actual !== $expected) {
                throw new RuntimeException;
            }
        }
    }
}
