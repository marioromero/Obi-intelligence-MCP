<?php

return [
    'guard' => 'web',

    'middleware' => [],

    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    // Passport tables belong only to the isolated control connection.
    'connection' => 'obi_control',
];
