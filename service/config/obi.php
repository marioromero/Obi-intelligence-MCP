<?php

$tokenHashes = array_values(array_filter(
    array_map(
        static fn (string $value): string => strtolower(trim($value)),
        explode(',', (string) env('OBI_STAGING_TOKEN_HASHES', '')),
    ),
    static fn (string $value): bool => $value !== '',
));

return [
    /*
    |--------------------------------------------------------------------------
    | Demo fixtures
    |--------------------------------------------------------------------------
    |
    | Synthetic demo tools are exposed only in local/testing. Staging requires
    | an explicit opt-in flag plus a configured test credential hash. Production
    | is always blocked regardless of these flags.
    |
    */
    'demo_enabled' => filter_var(env('OBI_DEMO_ENABLED', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Synthetic staging access
    |--------------------------------------------------------------------------
    |
    | Staging never uses OAuth here. Clients send a high-entropy Bearer test
    | token over HTTPS; the server stores only its SHA-256 hex digest. Keep
    | multiple digests briefly to rotate, and remove a digest to revoke it.
    | Malformed digests fail closed in App\Support\StagingAccess.
    |
    */
    'staging' => [
        'enabled' => filter_var(env('OBI_STAGING_ENABLED', false), FILTER_VALIDATE_BOOL),
        'token_hashes' => $tokenHashes,
    ],
];
