<?php

namespace App\Console\Commands;

use App\Models\PilotUser;
use App\Query\MariaSession;
use App\Query\ReaderProfile;
use App\Query\Structure;
use App\Registry\Installation;
use App\Support\ControlDatabase;
use App\Support\OAuthMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class InstallSource extends Command
{
    protected $signature = 'obi:install-source';

    protected $description = 'Verify and register a MariaDB source for the sole OAuth reader';

    public function handle(MariaSession $session): int
    {
        try {
            $id = $this->registerSource($session);
            $this->line($id);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Source installation denied.');

            return self::FAILURE;
        }
    }

    public function registerSource(MariaSession $session): string
    {
        if (! Installation::enabled()) {
            throw new RuntimeException;
        }
        $db = DB::connection(ControlDatabase::CONNECTION);

        return $db->transaction(function () use ($db, $session) {
            $analytics = Installation::analytics();
            $pin = $analytics ? config('analytics.principal') : null;
            $tenant = (string) Str::uuid();
            $id = (string) Str::uuid();
            if ($pin !== null) {
                // Reuse the operator-selected principal without changing any old membership.
                if (! is_string($pin) || ! Str::isUuid($pin) || $db->table('obi_sources')->where('endpoint_ref', 'installation')->exists()) {
                    throw new RuntimeException;
                }
                $identity = $db->table('obi_principals')->where(['id' => $pin, 'active' => true, 'issuer' => OAuthMode::issuer()])->sole();
                PilotUser::where(['id' => $identity->subject, 'is_active' => true])->sole();
                $principal = $identity->id;
            } else {
                foreach (['obi_sources', 'obi_tenants', 'obi_principals', 'obi_memberships'] as $table) {
                    if ($db->table($table)->exists()) {
                        throw new RuntimeException;
                    }
                }
                $user = PilotUser::where('is_active', true)->sole();
                $principal = (string) Str::uuid();
                $db->table('obi_principals')->insert(['id' => $principal, 'issuer' => OAuthMode::issuer(), 'subject' => $user->id, 'active' => true]);
            }
            $db->table('obi_tenants')->insert(['id' => $tenant, 'active' => true]);
            if ($pin !== null) {
                $db->table('obi_principals')->where('id', $principal)->update(['selected_tenant' => $tenant]);
            }
            $db->table('obi_memberships')->insert(['id' => (string) Str::uuid(), 'principal_id' => $principal, 'tenant_id' => $tenant, 'role' => 'reader', 'active' => true]);
            $policy = ['version' => 1, 'allowlist' => array_keys(Installation::columns()), 'rows' => 100, 'seconds' => 2, 'bytes' => 32768];
            if ($analytics) {
                foreach (['rows', 'bytes', 'seconds'] as $name) {
                    $policy[$name] = filter_var(config('analytics.'.$name), FILTER_VALIDATE_INT);
                }
            }
            $db->table('obi_sources')->insert(['id' => $id, 'tenant_id' => $tenant, 'active' => true,
                'code' => 'company', 'driver' => 'mariadb', 'dialect' => 'mariadb', 'endpoint_ref' => 'installation',
                'credential_ref' => 'reader', 'policy' => json_encode($policy, JSON_THROW_ON_ERROR)]);
            $profile = ReaderProfile::resolve($id);
            $session->run($profile, fn ($pdo) => Structure::candidate(Structure::inspect($pdo, $profile), $profile, 'es', 'CLP', 'UTC'));

            return $id;
        });
    }
}
