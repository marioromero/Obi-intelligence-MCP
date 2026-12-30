<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Demo fixtures
    |--------------------------------------------------------------------------
    |
    | Synthetic demo tools are only exposed in the local and testing
    | environments. Production is always blocked regardless of this flag.
    |
    */
    'demo_enabled' => filter_var(env('OBI_DEMO_ENABLED', true), FILTER_VALIDATE_BOOL),
];
