<?php

namespace App\Console\Commands;

use App\Context\Catalog;
use App\Context\PrivateImport;
use App\Models\PilotUser;
use App\Pilot\PilotMode;
use App\Pilot\Retail;
use App\Query\MariaSession;
use App\Query\ReaderProfile;
use App\Query\Structure;
use App\Support\ControlDatabase;
use App\Support\OAuthMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;

final class RetailPilotCommand extends Command
{
    protected $signature = 'obi:retail-init';

    protected $description = 'Initialize the empty, isolated staging registry for the approved retail fixture';

    public function handle(Catalog $catalog, MariaSession $session): int
    {
        try {
            if (! PilotMode::enabled() || PilotUser::count() !== 2 || (! PilotMode::memory() && PrivateImport::read('retail.json') !== Retail::document())) {
                throw new RuntimeException;
            }
            $db = DB::connection(ControlDatabase::CONNECTION);
            $db->transaction(function () use ($db, $catalog, $session) {
                if ($db->table('obi_tenants')->exists() || $db->table('obi_principals')->exists()) {
                    throw new RuntimeException;
                }
                foreach (Retail::SHOPS as $shop => $source) {
                    $user = PilotUser::where(['email' => $shop.'@example.test', 'is_active' => true])->sole();
                    $tenant = (string) Str::uuid();
                    $principal = (string) Str::uuid();
                    $db->table('obi_tenants')->insert(['id' => $tenant, 'active' => true]);
                    $db->table('obi_principals')->insert(['id' => $principal, 'subject' => $user->getKey(), 'issuer' => OAuthMode::issuer(), 'active' => true]);
                    $db->table('obi_memberships')->insert(['id' => (string) Str::uuid(), 'principal_id' => $principal, 'tenant_id' => $tenant, 'role' => 'reader', 'active' => true]);
                    if (PilotMode::memory()) {
                        $db->table('obi_sources')->insert(['id' => $source, 'tenant_id' => $tenant, 'code' => $shop, 'driver' => 'retail_memory', 'dialect' => 'sqlite',
                            'endpoint_ref' => 'memory', 'credential_ref' => 'none', 'policy' => json_encode(Retail::POLICY, JSON_THROW_ON_ERROR), 'active' => true]);
                    } else {
                        $db->table('obi_sources')->insert(['id' => $source, 'tenant_id' => $tenant, 'code' => $shop, 'driver' => 'mariadb', 'dialect' => 'mariadb',
                            'endpoint_ref' => 'retail', 'credential_ref' => 'obi_lab_'.$shop, 'policy' => json_encode(Retail::POLICY, JSON_THROW_ON_ERROR), 'active' => true]);
                        $profile = ReaderProfile::resolve($source);
                        $session->run($profile, function (PDO $pdo) use ($profile) {
                            Structure::inspect($pdo, $profile);
                            Retail::verify($pdo, $profile->schema);
                        });
                    }
                    $v = $catalog->manage('import', $source, PilotMode::memory() ? null : 'retail.json');
                    $catalog->manage('approve', $v);
                    $catalog->manage('activate', $v);
                }
            });
            $this->info('Retail pilot verified.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Retail pilot refused.');

            return self::FAILURE;
        }
    }
}
