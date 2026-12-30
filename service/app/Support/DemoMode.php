<?php

namespace App\Support;

final class DemoMode
{
    public static function enabled(): bool
    {
        if (! (bool) config('obi.demo_enabled', false)) {
            return false;
        }

        if (app()->environment(['local', 'testing'])) {
            return true;
        }

        return app()->environment('staging')
            && (StagingAccess::configured() || OAuthMode::enabled());
    }
}
