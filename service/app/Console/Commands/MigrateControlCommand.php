<?php

namespace App\Console\Commands;

use App\Support\ControlDatabase;
use Illuminate\Console\Command;

final class MigrateControlCommand extends Command
{
    protected $signature = 'obi:control-migrate';

    protected $description = 'Run OAuth pilot migrations only on the explicitly configured isolated control SQLite database';

    public function handle(): int
    {
        if (! app()->environment(['staging', 'testing'])) {
            $this->components->error('Refusing to migrate outside staging/testing.');

            return self::FAILURE;
        }

        if (! filter_var(config('obi.oauth.enabled', false), FILTER_VALIDATE_BOOL)) {
            $this->components->error('OAuth pilot is not enabled; refusing to migrate.');

            return self::FAILURE;
        }

        if (! ControlDatabase::configured()) {
            $this->components->error('OBI_CONTROL_DATABASE must be an explicit private absolute SQLite path isolated from the web root/default DB.');

            return self::FAILURE;
        }

        $this->call('migrate', [
            '--database' => ControlDatabase::CONNECTION,
            '--path' => [
                base_path('database/control-migrations'),
                base_path('vendor/laravel/passport/database/migrations'),
            ],
            '--realpath' => true,
            '--force' => true,
        ]);

        return self::SUCCESS;
    }
}
