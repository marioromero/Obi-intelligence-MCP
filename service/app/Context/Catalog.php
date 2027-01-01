<?php

namespace App\Context;

use App\Pilot\PilotMode;
use App\Pilot\Retail;
use App\Registry\Installation;
use App\Registry\SourceConfig;
use App\Support\ControlDatabase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

final class Catalog
{
    public static function source(Connection $db, string $id): stdClass
    {
        $row = $db->table('obi_sources')->where('id', $id)->where('active', true)->sole();
        $db->table('obi_tenants')->where('id', $row->tenant_id)->where('active', true)->sole();
        $row->policy = json_decode($row->policy, true, 16, JSON_THROW_ON_ERROR);
        SourceConfig::check((array) $row);

        return $row;
    }

    public static function binding(stdClass $source): string
    {
        if ($source->driver === 'retail_memory') {
            return hash('sha256', json_encode([$source, 'retail-memory-v1', Retail::rows($source->code)], JSON_THROW_ON_ERROR));
        }
        $binding = [$source, Installation::endpoint($source->endpoint_ref)];
        $profile = Installation::profile($source->id);
        if ($profile !== null) {
            $binding[] = $profile;
        }

        return hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR));
    }

    private static function checkedDocument(string $json, stdClass $source): void
    {
        $doc = Metadata::parse($json, $source->policy['allowlist']);
        if (($doc->schema === 2) !== Installation::analytics()) {
            throw new RuntimeException('INVALID_CONTEXT');
        }
        if ($doc->schema === 2) {
            $shape = [];
            foreach ($doc->tables as $table) {
                $shape[$table->name] = array_column($table->columns, 'name');
            }
            if ($shape !== Installation::columns()) {
                throw new RuntimeException('INVALID_CONTEXT');
            }
        }
    }

    public function manage(string $action, string $id, ?string $file = null): string
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException;
        }
        $json = $action === 'import' ? (PilotMode::memory() && $file === null
            ? Retail::memoryDocument() : PrivateImport::read($file)) : null;
        $db = DB::connection(ControlDatabase::CONNECTION);

        return $db->transaction(function () use ($action, $id, $json, $db) {
            $now = now()->timestamp;
            $records = $db->table('obi_contexts');
            if ($action === 'import') {
                $source = self::source($db, $id);
                self::checkedDocument($json, $source);
                $version = (string) Str::uuid();
                $records->insert(['version' => $version, 'source_id' => $id, 'binding' => self::binding($source),
                    'document' => $json, 'created_at' => $now]);

                return $version;
            }
            $query = (clone $records)->where('version', $id);
            $row = $query->sole();
            $query->where('state', $row->state);
            if ($action === 'revoke' && in_array($row->state, ['draft', 'approved', 'active'], true)) {
                $changes = ['state' => 'revoked', 'ended_at' => $now];
            } else {
                $source = self::source($db, $row->source_id);
                if (! hash_equals($row->binding, self::binding($source))) {
                    throw new RuntimeException;
                }
                self::checkedDocument($row->document, $source);
                if ($action === 'review') {
                    return $row->source_id.' '.$row->state.' '.hash('sha256', $row->document);
                }
                if ($action === 'approve' && $row->state === 'draft') {
                    $changes = ['state' => 'approved', 'approved_at' => $now];
                } elseif ($action === 'activate' && $row->state === 'approved' && $row->approved_at !== null) {
                    $records->where('source_id', $row->source_id)->where('state', 'active')
                        ->update(['state' => 'replaced', 'ended_at' => $now]);
                    $changes = ['state' => 'active', 'activated_at' => $now, 'expires_at' => $now + 90 * 86400];
                } else {
                    throw new RuntimeException;
                }
            }
            if ($query->update($changes) !== 1) {
                throw new RuntimeException;
            }

            return $id;
        });
    }
}
