<?php

namespace App\Console\Commands;

use App\Context\PrivateImport;
use App\Query\MariaSession;
use App\Query\ReaderProfile;
use App\Query\Structure;
use App\Support\OAuthMode;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

final class ExportStructure extends Command
{
    protected $signature = 'obi:structure {source} {language} {currency} {timezone}';

    protected $description = 'Export private structural candidate without rows or approval';

    public function handle(MariaSession $session): int
    {
        try {
            $id = $this->argument('source');
            if (! OAuthMode::enabled() || ! Str::isUuid($id)) {
                return self::FAILURE;
            }
            $profile = ReaderProfile::resolve($id);
            $tables = $session->run($profile, fn ($pdo) => Structure::inspect($pdo, $profile));
            $json = Structure::candidate($tables, $profile, $this->argument('language'), $this->argument('currency'), $this->argument('timezone'));
            $name = 'candidate-'.Str::uuid().'.json';
            $mask = umask(0077);
            try {
                $file = fopen(PrivateImport::directory().'/'.$name, 'xb');
                if (! $file) {
                    return self::FAILURE;
                }
                try {
                    if (fwrite($file, $json) !== strlen($json) || ! fflush($file)) {
                        return self::FAILURE;
                    }
                } finally {
                    fclose($file);
                }
            } finally {
                umask($mask);
            }
            $this->line($name);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Export denied.');

            return self::FAILURE;
        }
    }
}
