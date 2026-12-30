<?php

return [
    // Dynamic client registration stays disabled; no wildcard redirects.
    'redirect_domains' => [],

    'custom_schemes' => [],

    'authorization_server' => env('OBI_OAUTH_ISSUER') ?: env('APP_URL'),
];
