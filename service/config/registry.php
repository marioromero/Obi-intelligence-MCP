<?php

// Private operator-managed mapping. Never accept endpoint definitions from requests.
return [
    'endpoints' => json_decode((string) env('OBI_ENDPOINTS_JSON', '{}'), true),
];
