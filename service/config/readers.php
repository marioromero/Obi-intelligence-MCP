<?php

return [
    'profiles' => json_decode((string) env('OBI_READER_PROFILES', '{}'), true),
];
