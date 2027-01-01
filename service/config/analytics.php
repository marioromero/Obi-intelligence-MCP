<?php

return [
    'principal' => env('OBI_READER_PRINCIPAL'),
    'rows' => env('OBI_PAGE_ROWS', 500),
    'bytes' => env('OBI_PAGE_BYTES', 262144),
    'seconds' => env('OBI_QUERY_SECONDS', 5),
];
