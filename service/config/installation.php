<?php

return [
    'profile' => env('OBI_INSTALL_PROFILE'),
    'mode' => env('OBI_DB_MODE', 'socket'),
    'socket' => env('OBI_DB_SOCKET'),
    'host' => env('OBI_DB_HOST'),
    'port' => env('OBI_DB_PORT', '3306'),
    'account_host' => env('OBI_DB_ACCOUNT_HOST', 'localhost'),
    'schema' => env('OBI_DB_SCHEMA'),
    'user' => env('OBI_DB_USER'),
    'columns' => json_decode((string) env('OBI_DB_COLUMNS', '{}'), true),
];
