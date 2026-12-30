<?php

namespace App\Console\Commands;

use App\Support\ControlDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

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

        $path = ControlDatabase::canonicalPath();

        if ($path === null || $path === ':memory:') {
            $this->components->error('OBI_CONTROL_DATABASE must be an explicit private absolute SQLite path isolated from the web root/default DB.');

            return self::FAILURE;
        }

        if (! is_file($path)) {
            $handle = @fopen($path, 'x');

            if ($handle === false) {
                $this->components->error('Unable to create the isolated control database file.');

                return self::FAILURE;
            }

            fclose($handle);
            @chmod($path, 0600);
        }

        if (! is_file($path) || ! is_readable($path) || ! is_writable($path)) {
            $this->components->error('Control database is not a readable/writable private file.');

            return self::FAILURE;
        }

        config(['database.connections.'.ControlDatabase::CONNECTION.'.database' => $path]);
        DB::purge(ControlDatabase::CONNECTION);

        try {
            $exitCode = $this->call('migrate', [
                '--database' => ControlDatabase::CONNECTION,
                '--path' => [
                    base_path('database/control-migrations'),
                    base_path('vendor/laravel/passport/database/migrations'),
                ],
                '--realpath' => true,
                '--force' => true,
            ]);
        } catch (Throwable) {
            $this->components->error('Control migration failed.');

            return self::FAILURE;
        }

        if ($exitCode !== self::SUCCESS) {
            $this->components->error('Control migration failed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
