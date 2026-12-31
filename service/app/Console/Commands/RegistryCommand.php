<?php

namespace App\Console\Commands;

use App\Registry\SourceConfig;
use App\Support\ControlDatabase;
use App\Support\OAuthMode;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class RegistryCommand extends Command
{
    protected $signature = 'obi:registry {action}';

    protected $description = 'Manage private control records with a hidden JSON input';

    private const TABLES = [
        'tenant' => 'obi_tenants', 'principal' => 'obi_principals',
        'membership' => 'obi_memberships', 'source' => 'obi_sources',
    ];

    public function handle(): int
    {
        try {
            if (! OAuthMode::enabled() || ! $this->input->isInteractive()) {
                throw new InvalidArgumentException;
            }
            $input = json_decode((string) $this->secret('Private JSON', false), true, 16, JSON_THROW_ON_ERROR);
            $db = DB::connection(ControlDatabase::CONNECTION);
            $id = $db->transaction(fn () => $this->apply($db, $this->argument('action'), $input));
            $this->line($id);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Registry operation denied.');

            return self::FAILURE;
        }
    }

    private function apply(Connection $db, string $action, array $input): string
    {
        if ($action === 'activate' || $action === 'revoke') {
            $this->fields($input, ['type', 'id']);
            $table = self::TABLES[$input['type']] ?? throw new InvalidArgumentException;
            $query = $db->table($table)->where('id', $input['id']);
            $row = $query->sole();
            if ($action === 'activate' && $table === 'obi_sources') {
                $row->policy = json_decode($row->policy, true, 16, JSON_THROW_ON_ERROR);
                SourceConfig::check((array) $row);
            }
            $query->update(['active' => $action === 'activate']);

            return $row->id;
        }
        if ($action === 'select') {
            $this->fields($input, ['principal_id', 'tenant_id']);
            $db->table('obi_memberships')->where($input)->where('active', true)->where('role', 'reader')->sole();
            $db->table('obi_tenants')->where('id', $input['tenant_id'])->where('active', true)->sole();
            $principal = $db->table('obi_principals')->where('id', $input['principal_id'])->where('active', true)->where('issuer', OAuthMode::issuer());
            $principal->sole();
            $principal->update(['selected_tenant' => $input['tenant_id']]);

            return $input['tenant_id'];
        }
        switch ($action) {
            case 'tenant':
                $this->fields($input, []);
                break;
            case 'principal':
                $this->fields($input, ['subject']);
                if (! is_int($input['subject']) || $input['subject'] < 1) {
                    throw new InvalidArgumentException;
                }
                $db->table('obi_pilot_users')->where('id', $input['subject'])->where('is_active', true)->sole();
                $input['issuer'] = OAuthMode::issuer();
                break;
            case 'membership':
                $this->fields($input, ['principal_id', 'tenant_id', 'role']);
                if ($input['role'] !== 'reader') {
                    throw new InvalidArgumentException;
                }
                break;
            case 'source':
                $this->fields($input, ['tenant_id', 'code', 'driver', 'dialect', 'endpoint_ref', 'credential_ref', 'policy']);
                SourceConfig::check($input);
                $input['policy'] = json_encode($input['policy'], JSON_THROW_ON_ERROR);
                break;
            default:
                throw new InvalidArgumentException;
        }
        $id = (string) Str::uuid();
        $db->table(self::TABLES[$action])->insert(['id' => $id] + $input);

        return $id;
    }

    private function fields(array $input, array $keys): void
    {
        if (count($input) !== count($keys) || array_diff($keys, array_keys($input))) {
            throw new InvalidArgumentException;
        }
        foreach (['id', 'principal_id', 'tenant_id'] as $field) {
            if (in_array($field, $keys, true) && ! Str::isUuid($input[$field])) {
                throw new InvalidArgumentException;
            }
        }
    }
}
