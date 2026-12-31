<?php

namespace App\Console\Commands;

use App\Context\Catalog;
use App\Support\OAuthMode;
use Illuminate\Console\Command;
use Throwable;

final class ContextCommand extends Command
{
    protected $signature = 'obi:context {action} {id}';

    protected $description = 'Import a private metadata file or manage a context version';

    public function handle(Catalog $catalog): int
    {
        try {
            $action = $this->argument('action');
            if (! OAuthMode::enabled() || ($action === 'import' && ! $this->input->isInteractive())) {
                return self::FAILURE;
            }
            $name = $action === 'import' ? $this->secret('Private filename', false) : null;
            $this->line($catalog->manage($action, $this->argument('id'), $name));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Context operation denied.');

            return self::FAILURE;
        }
    }
}
