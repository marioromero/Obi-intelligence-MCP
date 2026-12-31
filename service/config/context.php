<?php

return [
    'directory' => env('OBI_CONTEXT_DIRECTORY'),
    'web_roots' => array_filter(explode(PATH_SEPARATOR, (string) env('OBI_CONTEXT_WEB_ROOTS', ''))),
];
