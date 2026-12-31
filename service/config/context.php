<?php

$roots = env('OBI_CONTEXT_WEB_ROOTS', '');

return [
    'directory' => env('OBI_CONTEXT_DIRECTORY'),
    'web_roots' => is_string($roots) && $roots !== '' ? explode(PATH_SEPARATOR, $roots) : [],
];
