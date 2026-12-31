<?php

namespace App\Query;

use Illuminate\Http\Request;

interface ReadAdapter
{
    public function query(Request $request, string $sourceId, string $version, #[\SensitiveParameter] string $sql): array;
}
