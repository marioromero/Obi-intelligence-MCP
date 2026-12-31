<?php

$tokenHashes = array_values(array_filter(
    array_map(
        static fn (string $value): string => strtolower(trim($value)),
        explode(',', (string) env('OBI_STAGING_TOKEN_HASHES', '')),
    ),
    static fn (string $value): bool => $value !== '',
));

return [
    'retail_pilot' => env('OBI_RETAIL_PILOT'),
    'retail_bruma_principal' => env('OBI_RETAIL_BRUMA_PRINCIPAL'),
    'retail_socket' => env('OBI_RETAIL_SOCKET'),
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

    /*
    |--------------------------------------------------------------------------
    | OAuth 2.1 synthetic pilot (staging/testing, explicit opt-in only)
    |--------------------------------------------------------------------------
    |
    | The pilot uses Laravel Passport with an isolated SQLite control database
    | and private OAuth keys. Production and default configuration fail closed.
    | Values below are non-secret configuration; keys, database and user
    | credentials stay in private files outside the repository and web root.
    |
    */
    'control' => [
        'connection' => 'obi_control',
    ],

    'oauth' => [
        'enabled' => filter_var(env('OBI_OAUTH_ENABLED', false), FILTER_VALIDATE_BOOL),
        'issuer' => env('OBI_OAUTH_ISSUER'),
        'redirect_uri' => env('OBI_OAUTH_REDIRECT_URI'),
        'client_name' => env('OBI_OAUTH_CLIENT_NAME', 'OBI Intelligence MCP Pilot'),
        'keys_path' => env('OBI_OAUTH_KEYS_PATH'),
        'access_token_ttl_minutes' => (int) env('OBI_OAUTH_ACCESS_TOKEN_TTL_MINUTES', 15),
        'refresh_token_ttl_days' => (int) env('OBI_OAUTH_REFRESH_TOKEN_TTL_DAYS', 30),
    ],
];
