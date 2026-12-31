<?php

namespace App\Context;

use App\Pilot\PilotMode;
use App\Pilot\Retail;
use App\Registry\SourceAccess;
use App\Support\ControlDatabase;
use App\Support\OAuthMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class BusinessContext
{
    public function __construct(private SourceAccess $access) {}

    public function assertCurrent(Request $request, string $sourceId, string $version): void
    {
        $this->read($request, $sourceId, Section::All, $version);
    }

    public function read(Request $request, ?string $sourceId = null, Section $section = Section::All, ?string $version = null): array
    {
        if (! OAuthMode::enabled()) {
            throw new AuthorizationException('FORBIDDEN');
        }

        $db = DB::connection(ControlDatabase::CONNECTION);

        return $db->transaction(function () use ($request, $db, $sourceId, $section, $version) {
            $visible = $this->access->visible($request, $sourceId);
            if ($sourceId === null) {
                if ($version !== null || $section !== Section::All) {
                    throw new AuthorizationException('FORBIDDEN');
                }

                return $this->bounded(['sources' => $visible]);
            }

            // Only an authorized source may produce a stale-version response.
            try {
                $source = Catalog::source($db, $sourceId);
                $now = now()->timestamp;
                $row = $db->table('obi_contexts')->where('source_id', $sourceId)
                    ->where('state', 'active')->whereNull('ended_at')->whereNotNull('approved_at')
                    ->where('activated_at', '<=', $now)->where('expires_at', '>', $now)
                    ->where('binding', Catalog::binding($source))->sole();
                if ($version !== null && $row->version !== $version) {
                    throw new RuntimeException;
                }
                if (app()->environment('staging') && PilotMode::enabled()
                    && ($row->document !== (PilotMode::memory() ? Retail::memoryDocument() : Retail::document()) || $source->policy !== Retail::POLICY)) {
                    throw new RuntimeException;
                }
                $doc = Metadata::parse($row->document, $source->policy['allowlist']);
            } catch (Throwable) {
                throw new RuntimeException('CONTEXT_STALE');
            }

            $out = [
                'source_id' => $sourceId, 'context_version' => $row->version, 'language' => $doc->language,
                'dialect' => $doc->dialect, 'currency' => $doc->currency, 'timezone' => $doc->timezone,
                'valid_from' => $row->activated_at, 'expires_at' => $row->expires_at,
                'limits' => array_intersect_key($source->policy, array_flip(['rows', 'bytes', 'seconds'])),
                'include' => $doc->include, 'exclude' => $doc->exclude, 'limitations' => $doc->limitations,
                'unverified' => $doc->unverified, 'missing_definitions' => 'unverified',
            ];
            if ($section !== Section::Semantics) {
                $out['tables'] = $doc->tables;
                $out['relationships'] = $doc->relationships;
            }
            if ($section !== Section::Structure) {
                $out['metrics'] = $doc->metrics;
                $out['states'] = $doc->states;
                $out['dates'] = $doc->dates;
            }

            return $this->bounded($out);
        });
    }

    private function bounded(array $payload): array
    {
        if (strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > Metadata::MAX_BYTES) {
            throw new RuntimeException('CONTEXT_TOO_LARGE');
        }

        return $payload;
    }
}
