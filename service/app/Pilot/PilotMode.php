<?php

namespace App\Pilot;

use App\Support\OAuthMode;
use RuntimeException;

final class PilotMode
{
    public static function enabled(): bool
    {
        $path = config('obi.retail_socket');

        return app()->environment('staging') && config('obi.retail_pilot') === 'retail-v1'
            && config('app.debug') === false && config('obi.staging.enabled') === false
            && config('obi.staging.token_hashes') === [] && OAuthMode::enabled()
            && config('app.url') === OAuthMode::issuer()
            && is_string($path) && preg_match('~\A(/[a-zA-Z0-9_-]+)+/db\.sock\z~', $path)
            && config('registry.endpoints') === ['retail' => ['mode' => 'socket', 'path' => $path]]
            && is_array(config('readers.profiles')) && count(config('readers.profiles')) === 2
            && ! array_diff(array_values(Retail::SHOPS), array_keys(config('readers.profiles')));
    }

    public static function assertReader(string $id, string $schema, string $user, string $ref, array $columns, array $policy, string $socket): void
    {
        $shop = array_search($id, Retail::SHOPS, true);
        if (! self::enabled() || ! $shop || $schema !== 'obi_lab_'.$shop || $user !== $schema || $ref !== $schema
            || $columns !== Retail::COLUMNS || $policy !== Retail::POLICY || $socket !== config('obi.retail_socket')) {
            throw new RuntimeException;
        }
    }
}
