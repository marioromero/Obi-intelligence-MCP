<?php

namespace App\Business;

use App\Support\ControlDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class Audit
{
    public function reserve(string $id, array $scope, ?string $source, string $operation): bool
    {
        $db = DB::connection(ControlDatabase::CONNECTION);

        return $db->transaction(function () use ($db, $id, $scope, $source, $operation) {
            $now = now()->timestamp;
            $events = $db->table('obi_business_audit');
            // Take the SQLite writer lock before counting concurrent reservations.
            $events->insert(['request_id' => $id, 'tenant_id' => $scope['tenant_id'], 'principal_id' => $scope['principal_id'],
                'source_id' => $source, 'operation' => $operation, 'started_at' => $now, 'status' => 'PENDING']);
            $window = $events->where('started_at', '>', $now - 60)->where('status', '!=', 'RATE_LIMIT');

            return (clone $window)->where('principal_id', $scope['principal_id'])->count() <= 30
                && ($source === null || (clone $window)->where('source_id', $source)->count() <= 60);
        });
    }

    public function finish(string $id, string $status, int $start, ?string $fingerprint, array $payload): void
    {
        $updated = DB::connection(ControlDatabase::CONNECTION)->table('obi_business_audit')
            ->where(['request_id' => $id, 'status' => 'PENDING'])->update([
                'status' => $status, 'duration_ms' => (int) ((hrtime(true) - $start) / 1e6),
                'query_fingerprint' => $fingerprint, 'rows' => $payload['row_count'] ?? null, 'truncated' => $payload['truncated'] ?? null,
            ]);
        if ($updated !== 1) {
            throw new RuntimeException;
        }
    }
}
