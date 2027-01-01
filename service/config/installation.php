<?php

return [
    'profile' => env('OBI_INSTALL_PROFILE'),
    'grant_mode' => env('OBI_DB_GRANT_MODE', 'columns'),
    'mode' => env('OBI_DB_MODE', 'socket'),
    'socket' => env('OBI_DB_SOCKET'),
    'host' => env('OBI_DB_HOST'),
    'port' => env('OBI_DB_PORT', '3306'),
    'account_host' => env('OBI_DB_ACCOUNT_HOST', 'localhost'),
    'schema' => env('OBI_DB_SCHEMA'),
    'user' => env('OBI_DB_USER'),
    'columns' => json_decode((string) env('OBI_DB_COLUMNS', '{}'), true),
    // Optional private JSON map for installations too large for a single environment variable.
    'columns_file' => env('OBI_DB_COLUMNS_FILE'),
    // MariaDB exposes JSON as LONGTEXT when the reader cannot see CHECK constraints.
    'json_columns' => json_decode((string) env('OBI_DB_JSON_COLUMNS', '[]'), true),
];
