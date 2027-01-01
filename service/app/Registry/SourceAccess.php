<?php

namespace App\Registry;

use App\Http\Middleware\AuthenticateMcp;
use App\Models\PilotUser;
use App\Pilot\PilotMode;
use App\Pilot\Retail;
use App\Support\ControlDatabase;
use App\Support\OAuthMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class SourceAccess
{
    public function __construct(private AuthenticateMcp $auth) {}

    /** @return list<array{id:string,code:string,dialect:string}> */
    public function visible(Request $request, ?string $sourceId = null): array
    {
        return $this->scope($request, $sourceId)['sources'];
    }

    public function scope(Request $request, ?string $sourceId = null): array
    {
        try {
            $user = $this->auth->verifyOAuth($request);
            if ($user instanceof PilotUser) {
                return $this->resolve($user, $sourceId);
            }
        } catch (Throwable) {
            // Never propagate storage errors, identifiers or endpoint details.
        }
        throw new AuthorizationException('FORBIDDEN');
    }

    private function resolve(PilotUser $user, ?string $sourceId): array
    {
        $db = DB::connection(ControlDatabase::CONNECTION);

        return $db->transaction(function () use ($db, $user, $sourceId) {
            $principal = $db->table('obi_principals')->where([
                'issuer' => OAuthMode::issuer(), 'subject' => $user->getKey(), 'active' => true,
            ])->sole();
            // Count even revoked memberships: revocation must never switch the tenant.
            $links = $db->table('obi_memberships')->where('principal_id', $principal->id);
            if ($principal->selected_tenant !== null) {
                $links->where('tenant_id', $principal->selected_tenant);
            }
            $link = $links->sole();
            if ($link->active !== 1 || $link->role !== 'reader'
                || ! $db->table('obi_tenants')->where('id', $link->tenant_id)->where('active', true)->exists()) {
                throw new AuthorizationException;
            }
            $sources = $db->table('obi_sources')->where('tenant_id', $link->tenant_id)->where('active', true);
            if ($sourceId !== null) {
                $sources->where('id', $sourceId);
            }
            $visible = [];
            foreach ($sources->orderBy('code')->get() as $source) {
                $source->policy = json_decode($source->policy, true, 16, JSON_THROW_ON_ERROR);
                SourceConfig::check((array) $source);
                $visible[] = ['id' => $source->id, 'code' => $source->code, 'dialect' => $source->dialect];
            }
            if ($sourceId !== null && ! $visible) {
                throw new AuthorizationException;
            }

            if (Installation::enabled()) {
                $pin = Installation::analytics() ? config('analytics.principal') : null;
                if (count($visible) !== 1 || $visible[0]['code'] !== 'company'
                    || ($pin !== null && (! is_string($pin) || $principal->id !== $pin || $principal->selected_tenant !== $link->tenant_id))
                    || ($pin === null && ($db->table('obi_sources')->count() !== 1 || $db->table('obi_principals')->count() !== 1))) {
                    throw new AuthorizationException;
                }
            }
            if (PilotMode::enabled()) {
                $shop = $visible[0]['code'] ?? '';
                $expected = Retail::SHOPS[$shop] ?? null;
                // The private pin is additional to OAuth and the active reader membership.
                // Keep fixture identities fixed even if an operator pins the wrong one.
                $pin = config('obi.retail_bruma_principal');
                $existingReader = $shop === 'bruma' && PilotMode::memory()
                    && is_string($pin) && Str::isUuid($pin) && $pin === $principal->id
                    && ! in_array($user->email, ['bruma@example.test', 'junco@example.test'], true);
                if (! $expected || count($visible) !== 1 || $visible[0]['id'] !== $expected
                    || (! $existingReader && $user->email !== $shop.'@example.test')) {
                    throw new AuthorizationException;
                }
            }

            return ['principal_id' => $principal->id, 'tenant_id' => $link->tenant_id, 'sources' => $visible];
        });
    }
}
